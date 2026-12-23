<?php

declare(strict_types=1);

namespace App\Modules\Venda\Policies;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;

/**
 * Quem decide o desconto dos outros (ADR-0040): o Admin de sistema, ou quem tem `desconto.aprovar`,
 * acesso a unidade e limite para aquele desconto. O proprio pedido, nunca — nem sendo Admin. As
 * recusas de momento (vencido, ja decidido) ficam no service.
 */
class AprovacaoDeDescontoPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->ehAdminDoSistema() || $usuario->can(PerfilAcesso::APROVAR_DESCONTO);
    }

    /** Ve o que pode decidir e o que ja decidiu. Quem nao pode aprovar nao fica sabendo do pedido. */
    public function view(Usuario $usuario, AprovacaoDeDesconto $aprovacao): bool
    {
        return $this->alcanca($usuario, $aprovacao)
            && ($aprovacao->cabeNoTeto($usuario->tetoDeAprovacaoDeDesconto()) || (int) $aprovacao->aprovador_id === (int) $usuario->id);
    }

    public function aprovar(Usuario $usuario, AprovacaoDeDesconto $aprovacao): bool
    {
        return $this->alcanca($usuario, $aprovacao) && $aprovacao->cabeNoTeto($usuario->tetoDeAprovacaoDeDesconto());
    }

    public function recusar(Usuario $usuario, AprovacaoDeDesconto $aprovacao): bool
    {
        return $this->aprovar($usuario, $aprovacao);
    }

    private function alcanca(Usuario $usuario, AprovacaoDeDesconto $aprovacao): bool
    {
        return $this->viewAny($usuario)
            && (int) $usuario->rede_id === (int) $aprovacao->rede_id
            && (int) $usuario->id !== (int) $aprovacao->solicitante_id
            && $usuario->podeAcessarEmpresa((int) $aprovacao->empresa_id);
    }
}
