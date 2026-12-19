<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Models;

use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;

/**
 * Permissao (Spatie) cujos perfis NAO passam pelo escopo de rede.
 *
 * O PermissionRegistrar monta UM cache para todas as redes com
 * `Permission::select()->with('roles')->get()`. Se o escopo valesse nesse eager load, o
 * cache sairia com os perfis da rede de quem o aqueceu e as demais perderiam as
 * permissoes. A rede de cada perfil continua garantida ao carregar os perfis do usuario.
 *
 * Use sempre esta classe (config `permission.models.permission`): os estaticos do
 * Permission base (`findByName`, `create`...) reapontam o registrar para a classe base.
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PerfilAcesso> $roles
 */
class Permissao extends Permission
{
    public function roles(): BelongsToMany
    {
        return parent::roles()->withoutGlobalScope(PerfilDaRedeScope::class);
    }
}
