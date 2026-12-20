<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, TipoAviso};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, Log};

/**
 * Bloqueio de conta por erros no codigo (spec 2026-12-20, secao 7.1): 5 erros de confirmacao
 * em qualquer lugar (login, "Confirme que e voce" ou Configuracoes) bloqueiam a CONTA por
 * 10 minutos. Quem conta os erros e decide bloquear e o chamador; aqui so se aplica.
 *
 * - A marca e a coluna `usuarios.bloqueado_ate` (dura com o cache limpo ou o app reiniciado)
 *   e vence sozinha — nao ha desbloqueio manual; redefinir a senha libera na hora.
 * - As sessoes abertas caem na proxima requisicao (`verificar.conta`, com a mensagem), como na
 *   suspensao; o login com a senha certa e recusado com a mensagem ate o fim do bloqueio.
 * - A protecao vem antes de tudo: trilha e avisos depois, e uma falha deles nao desfaz o bloqueio.
 */
class BloqueioDeConta
{
    public const MINUTOS = 10;

    /** No maximo um aviso por hora por pessoa bloqueada (a pessoa e os Admins da rede). */
    private const SEGUNDOS_ENTRE_AVISOS = 3600;

    public function __construct(
        private AvisosDeSeguranca $avisos,
    ) {}

    /**
     * Bloquear de novo durante o bloqueio recomeca os 10 minutos e deixa outra linha na trilha
     * (cada estouro e um fato); o e-mail sai no maximo uma vez por hora.
     */
    public function bloquear(Usuario $usuario, OrigemDoBloqueio $origem): void
    {
        // Sem fracao de segundo: o banco guarda segundos inteiros e a instancia fica igual a ele.
        $ate = now()->addMinutes(self::MINUTOS)->startOfSecond();

        // Update em massa, sem os eventos do model: o diff automatico ignora a coluna de qualquer
        // jeito; a linha manual conta a historia.
        Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->update(['bloqueado_ate' => $ate]);

        $usuario->forceFill(['bloqueado_ate' => $ate])->syncOriginalAttributes(['bloqueado_ate']);

        $this->semDerrubar(fn () => activity('acessos')
            ->performedOn($usuario)
            ->causedByAnonymous()
            ->withProperties(['origem' => $origem->value])
            ->log(DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value));

        // So ids e o lugar — nunca senha, codigo nem e-mail.
        Log::channel(config('seguranca.log_canal'))->warning('Conta bloqueada por erros no código', [
            'evento' => 'seguranca.conta_bloqueada',
            'usuario_id' => $usuario->getKey(),
            'rede_id' => $usuario->rede_id,
            'origem' => $origem->value,
        ]);

        $this->semDerrubar(fn () => $this->avisar($usuario));
    }

    /** Redefinir a senha libera a conta na hora. Conta sem bloqueio nao muda. */
    public function liberar(Usuario $usuario): void
    {
        $estavaBloqueada = $usuario->estaBloqueado();

        Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->whereNotNull('bloqueado_ate')
            ->update(['bloqueado_ate' => null]);

        $usuario->forceFill(['bloqueado_ate' => null])->syncOriginalAttributes(['bloqueado_ate']);

        if ($estavaBloqueada) {
            Log::channel(config('seguranca.log_canal'))->info('Conta liberada ao redefinir a senha', [
                'evento' => 'seguranca.conta_liberada',
                'usuario_id' => $usuario->getKey(),
                'rede_id' => $usuario->rede_id,
            ]);
        }
    }

    /**
     * O texto fixo da spec, com o fim do bloqueio no fuso de exibicao (o app roda em UTC).
     * O minuto e arredondado para cima: a mensagem nunca promete um horario em que a conta
     * ainda esta bloqueada.
     */
    public function mensagem(Usuario $usuario): string
    {
        $ate = ($usuario->bloqueado_ate ?? now()->addMinutes(self::MINUTOS))
            ->copy()
            ->setTimezone((string) config('auditoria.fuso'));

        $horario = $this->arredondarParaCima($ate)->format('H:i');

        return "Por segurança, esta conta está bloqueada até as {$horario} por causa de várias tentativas com o código errado. Se não foi você, redefina sua senha.";
    }

    private function arredondarParaCima(Carbon $momento): Carbon
    {
        return $momento->second === 0 && $momento->microsecond === 0
            ? $momento
            : $momento->copy()->startOfMinute()->addMinute();
    }

    /** A pessoa e os outros Admins da rede (ela mesma fora, se for Admin), 1 vez por hora. */
    private function avisar(Usuario $usuario): void
    {
        if (! Cache::add("aviso-bloqueio:{$usuario->getKey()}", 1, self::SEGUNDOS_ENTRE_AVISOS)) {
            return;
        }

        $this->avisos->avisarUsuario($usuario, TipoAviso::ContaBloqueadaPorErros);
        $this->avisos->avisarAdminsDaRede(
            (int) $usuario->rede_id,
            TipoAviso::ContaDeUsuarioBloqueada,
            ['usuario' => $usuario->nome],
            excetoUsuarioId: (int) $usuario->getKey(),
        );
    }

    /** Trilha e avisos nunca desfazem nem impedem o bloqueio: a falha e reportada. */
    private function semDerrubar(\Closure $acao): void
    {
        try {
            $acao();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
