<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Policies;

use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Usuario\Models\Usuario;

/**
 * Computador autorizado (ADR-0035): so o Admin do sistema DA MESMA rede ve e decide os pedidos —
 * "quem aprova e sempre do perfil Admin". As recusas de regra (ja decidido, pedido de Admin, o
 * proprio navegador em uso) ficam no service.
 */
class AutorizacaoDeComputadorPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->ehAdminDoSistema();
    }

    public function aprovar(Usuario $usuario, AutorizacaoDeComputador $autorizacao): bool
    {
        return $this->daRede($usuario, $autorizacao);
    }

    public function recusar(Usuario $usuario, AutorizacaoDeComputador $autorizacao): bool
    {
        return $this->daRede($usuario, $autorizacao);
    }

    public function revogar(Usuario $usuario, AutorizacaoDeComputador $autorizacao): bool
    {
        return $this->daRede($usuario, $autorizacao);
    }

    private function daRede(Usuario $usuario, AutorizacaoDeComputador $autorizacao): bool
    {
        return $usuario->ehAdminDoSistema() && (int) $usuario->rede_id === (int) $autorizacao->rede_id;
    }
}
