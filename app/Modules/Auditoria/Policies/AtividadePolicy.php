<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Policies;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;

/**
 * A auditoria e do dono da rede: so o perfil Admin (de sistema) consulta e exporta — nenhuma
 * permissao avulsa abre o relatorio, que traz IP e navegador de toda a equipe. Mesmo molde
 * da FaturaPolicy.
 *
 * Esta Policy decide QUEM ve; QUAL rede aparece e decisao do AuditoriaService, que filtra
 * explicitamente pela rede (alem do escopo de leitura do model).
 */
class AtividadePolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->hasRole(PerfilAcesso::ADMIN);
    }

    public function exportar(Usuario $usuario): bool
    {
        return $usuario->hasRole(PerfilAcesso::ADMIN);
    }
}
