<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Support\Str;

/**
 * Suspensao de conta (GuardaBot parte 2, fase B). Quem decide suspender e o
 * chamador; aqui so se aplica: marca a conta, gira o remember_token (derruba o
 * "lembrar de mim") e, com sessoes no banco, apaga as sessoes do usuario. As
 * sessoes em outros drivers caem na proxima requisicao (`verificar.conta`).
 *
 * Trilha (log `acessos`): a suspensao e do sistema (sem causer), com o motivo; a reativacao,
 * de quem reativou. As colunas `suspenso_em`/`motivo_suspensao` ficam fora do diff automatico.
 */
class SuspensaoDeConta
{
    public const MENSAGEM = 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.';

    /**
     * Devolve true so para a chamada que suspendeu de fato; false quando a conta ja estava
     * suspensa (idempotente) — inclusive se outra requisicao suspendeu no meio do caminho.
     */
    public function suspender(Usuario $usuario, string $motivo): bool
    {
        $marcas = [
            'suspenso_em' => now(),
            'motivo_suspensao' => $motivo,
            'remember_token' => Str::random(60),
        ];

        // Atomico: o banco decide quem chega primeiro (dois eventos altos ao mesmo tempo nao
        // avisam os Admins duas vezes). Update em massa, sem os eventos do model: o diff
        // automatico ignora estas colunas de qualquer jeito; a linha manual conta a historia.
        $suspendeu = Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->whereNull('suspenso_em')
            ->update($marcas) === 1;

        if (! $suspendeu) {
            return false;
        }

        // Quem chamou (e o guard, se for o usuario logado) passa a ver a conta suspensa.
        $usuario->forceFill($marcas)->syncOriginalAttributes(array_keys($marcas));

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->getKey())->delete();
        }

        activity('acessos')
            ->performedOn($usuario)
            ->causedByAnonymous()
            ->withProperties(['motivo' => $motivo])
            ->log(DescricaoAtividade::ContaSuspensa->value);

        Log::channel(config('seguranca.log_canal'))->warning('Conta suspensa por segurança', [
            'evento' => 'seguranca.suspensao',
            'usuario_id' => $usuario->getKey(),
            'motivo' => $motivo,
        ]);

        return true;
    }

    public function reativar(Usuario $usuario, Usuario $ator): void
    {
        $usuario->forceFill(['suspenso_em' => null, 'motivo_suspensao' => null])->save();

        activity('acessos')
            ->performedOn($usuario)
            ->causedBy($ator)
            ->log(DescricaoAtividade::ContaReativada->value);

        Log::channel(config('seguranca.log_canal'))->info('Conta reativada', [
            'evento' => 'seguranca.reativacao',
            'usuario_id' => $usuario->getKey(),
            'ator_id' => $ator->getKey(),
        ]);
    }
}
