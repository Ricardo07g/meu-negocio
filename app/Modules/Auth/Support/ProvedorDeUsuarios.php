<?php

declare(strict_types=1);

namespace App\Modules\Auth\Support;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * O provedor Eloquent de sempre, com uma diferenca: refazer o hash da MESMA senha (custo do bcrypt
 * mudou no login, ou o `logoutOtherDevices` ao ligar o 2FA) nao conta como troca de senha. Sem isso,
 * o `Usuario::saving` marcaria `senha_alterada_em` e quem so ligou o 2FA escaparia do pedido de troca
 * do Admin e zeraria o prazo da troca periodica (ADR-0034).
 */
class ProvedorDeUsuarios extends EloquentUserProvider
{
    /** @param  array<string, mixed>  $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        Usuario::semMarcarTrocaDeSenha(fn () => parent::rehashPasswordIfRequired($user, $credentials, $force));
    }
}
