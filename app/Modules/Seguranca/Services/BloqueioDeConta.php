<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auth\Support\PendenciaDoisFatores;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, TipoAviso};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\{Carbon, Str};
use Illuminate\Support\Facades\{Auth, Cache, Log, RateLimiter};

/**
 * Bloqueio de conta por erros no codigo (spec 2026-12-20, secao 7.1): 5 erros de confirmacao
 * em qualquer lugar (login, "Confirme que e voce" ou Configuracoes) bloqueiam a CONTA por
 * 10 minutos. Quem conta os erros e decide bloquear e o chamador; aqui so se aplica.
 *
 * - A marca e a coluna `usuarios.bloqueado_ate` (dura com o cache limpo ou o app reiniciado)
 *   e vence sozinha — nao ha desbloqueio manual; redefinir a senha libera na hora.
 * - O bloqueio e da conta: todas as sessoes abertas ANTES dele caem (`verificar.conta`), mesmo a
 *   que so volta depois do fim — cada sessao guarda quando autenticou (`marcarEntrada`, no evento
 *   `Login`) — e o "manter conectado" e invalidado (o `remember_token` gira, como na suspensao).
 *   O login com a senha certa e recusado com a mensagem ate o fim do bloqueio.
 * - A protecao vem antes de tudo: trilha, log e avisos depois, e uma falha deles nao desfaz o bloqueio.
 */
class BloqueioDeConta
{
    public const MINUTOS = 10;

    /** Na sessao: quando ela autenticou (timestamp), por senha, 2FA ou "manter conectado". */
    public const CHAVE_AUTENTICADO_EM = 'seguranca.autenticado_em';

    /** Sessao aberta antes de um bloqueio que ja terminou: a conta esta livre, a sessao nao. */
    public const MENSAGEM_SESSAO_ANTERIOR = 'Por segurança, sua sessão foi encerrada. Entre novamente.';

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

        // Girar o `remember_token` derruba o "manter conectado" de todo aparelho, mesmo o que nao
        // for usado durante o bloqueio. Update em massa, sem os eventos do model: o diff
        // automatico ignora as colunas de qualquer jeito; a linha manual conta a historia.
        $marcas = ['bloqueado_ate' => $ate, 'remember_token' => Str::random(60)];

        Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->update($marcas);

        $usuario->forceFill($marcas)->syncOriginalAttributes(array_keys($marcas));

        // O bloqueio substitui os contadores (o da confirmacao e o do codigo no login, por conta):
        // sem isso, quem redefine a senha durante o bloqueio ainda encontraria o contador esgotado
        // ("aguarde" no "Confirme que e voce") ou um erro de sobra no login.
        $this->semDerrubar(function () use ($usuario): void {
            RateLimiter::clear(ConfirmacaoDeIdentidade::chaveDasTentativas($usuario));
            RateLimiter::clear(PendenciaDoisFatores::chaveDosErrosDaConta($usuario));
        });

        $this->semDerrubar(fn () => activity('acessos')
            ->performedOn($usuario)
            ->causedByAnonymous()
            ->withProperties(['origem' => $origem->value])
            ->log(DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value));

        // So ids e o lugar — nunca senha, codigo nem e-mail.
        $this->semDerrubar(fn () => Log::channel(config('seguranca.log_canal'))->warning('Conta bloqueada por erros no código', [
            'evento' => 'seguranca.conta_bloqueada',
            'usuario_id' => $usuario->getKey(),
            'rede_id' => $usuario->rede_id,
            'origem' => $origem->value,
        ]));

        // A mensagem do bloqueio em outras telas (login, sessoes abertas) explica pelo que a pessoa
        // errou. So texto: sem o cache (limpo, fora do ar) a mensagem cai na regra do metodo.
        $this->semDerrubar(fn () => Cache::put(self::chaveDaOrigem($usuario), $origem->value, $ate));

        $this->semDerrubar(fn () => $this->avisar($usuario));
    }

    private static function chaveDaOrigem(Usuario $usuario): string
    {
        return "bloqueio-origem:{$usuario->getKey()}";
    }

    private function origemGuardada(Usuario $usuario): ?OrigemDoBloqueio
    {
        try {
            return OrigemDoBloqueio::tryFrom((string) Cache::get(self::chaveDaOrigem($usuario)));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Ouvinte do evento `Login` (senha, 2FA ou "manter conectado"): guarda na sessao quando ela
     * autenticou, para o `verificar.conta` reconhecer a sessao aberta antes de um bloqueio.
     */
    public function marcarEntrada(Login $evento): void
    {
        $guard = Auth::guard($evento->guard);

        if ($guard instanceof SessionGuard) {
            $guard->getSession()->put(self::CHAVE_AUTENTICADO_EM, now()->getTimestamp());
        }
    }

    /**
     * A sessao autenticou antes do ultimo bloqueio da conta (que pode ja ter terminado)? Sessao
     * sem a marca conta como anterior (e de antes desta regra) — mas so pesa para conta que ja foi
     * bloqueada: `bloqueado_ate` nulo (nunca bloqueada, ou liberada ao redefinir a senha, que ja
     * derruba as outras sessoes pelo `auth.session`) deixa passar.
     */
    public function sessaoAnteriorAoBloqueio(Request $request, Usuario $usuario): bool
    {
        if ($usuario->bloqueado_ate === null || ! $request->hasSession()) {
            return false;
        }

        $inicioDoBloqueio = $usuario->bloqueado_ate->getTimestamp() - self::MINUTOS * 60;
        $autenticadoEm = $request->session()->get(self::CHAVE_AUTENTICADO_EM);

        return ! is_numeric($autenticadoEm) || (int) $autenticadoEm < $inicioDoBloqueio;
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
     * ainda esta bloqueada. O motivo segue o metodo de confirmacao da pessoa: com 2FA, o codigo;
     * sem 2FA, so a senha pode ter sido errada (a tela nao fala de um codigo que ela nao tem). Na
     * troca de senha obrigatoria so se digita senha: ali a mensagem fala da senha mesmo com 2FA —
     * tambem no login e nas sessoes abertas durante o bloqueio (a origem fica no cache).
     */
    public function mensagem(Usuario $usuario, ?OrigemDoBloqueio $origem = null): string
    {
        $origem ??= $this->origemGuardada($usuario);

        $ate = ($usuario->bloqueado_ate ?? now()->addMinutes(self::MINUTOS))
            ->copy()
            ->setTimezone((string) config('auditoria.fuso'));

        $horario = $this->arredondarParaCima($ate)->format('H:i');
        $errado = $usuario->temDoisFatoresAtivo() && $origem !== OrigemDoBloqueio::TrocaDeSenha
            ? 'o código errado'
            : 'a senha errada';

        return "Por segurança, esta conta está bloqueada até as {$horario} por causa de várias tentativas com {$errado}. Se não foi você, redefina sua senha.";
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
