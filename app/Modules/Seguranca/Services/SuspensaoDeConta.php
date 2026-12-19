<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Support\Str;

/**
 * Suspensao de conta (GuardaBot parte 2, fase B). Quem decide suspender e o
 * chamador; aqui so se aplica: marca a conta, gira o remember_token (derruba o
 * "lembrar de mim") e, com sessoes no banco, apaga as sessoes do usuario. As
 * sessoes em outros drivers caem na proxima requisicao (`verificar.conta`).
 */
class SuspensaoDeConta
{
    public const MENSAGEM = 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.';

    /** Devolve false quando a conta ja estava suspensa (idempotente). */
    public function suspender(Usuario $usuario, string $motivo): bool
    {
        if ($usuario->estaSuspenso()) {
            return false;
        }

        $usuario->forceFill([
            'suspenso_em' => now(),
            'motivo_suspensao' => $motivo,
            'remember_token' => Str::random(60),
        ])->save();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->getKey())->delete();
        }

        activity()
            ->performedOn($usuario)
            ->causedByAnonymous()
            ->event('suspensao')
            ->withProperties(['motivo' => $motivo])
            ->log('Conta suspensa por segurança');

        Log::channel(config('seguranca.log_canal'))->warning('Conta suspensa por segurança', [
            'usuario_id' => $usuario->getKey(),
            'motivo' => $motivo,
        ]);

        return true;
    }

    public function reativar(Usuario $usuario, Usuario $ator): void
    {
        $usuario->forceFill(['suspenso_em' => null, 'motivo_suspensao' => null])->save();

        activity()
            ->performedOn($usuario)
            ->causedBy($ator)
            ->event('reativacao')
            ->log('Conta reativada');
    }
}
