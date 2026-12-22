<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Policies;

use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;

/**
 * O tenant so consulta e edita o cadastro da unidade. Contratar ou encerrar unidade e ato comercial
 * do operador (`php artisan empresa:contratar`), fora do painel — por isso nao ha `create`/`delete`.
 */
class EmpresaPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('empresa.ver');
    }

    public function update(Usuario $usuario, Empresa $empresa): bool
    {
        return $usuario->rede_id === $empresa->rede_id
            && $usuario->podeAcessarEmpresa($empresa->id)
            && $usuario->can('empresa.editar');
    }
}
