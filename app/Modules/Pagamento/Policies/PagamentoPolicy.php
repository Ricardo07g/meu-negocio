<?php

declare(strict_types=1);

namespace App\Modules\Pagamento\Policies;

use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Usuario\Models\Usuario;

/**
 * O titulo a receber nasce da venda e sai pelo cancelamento da venda ou da parcela: nao ha criar nem
 * excluir avulso (por isso nao ha `create`/`delete`).
 */
class PagamentoPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('pagamento.ver');
    }

    public function view(Usuario $usuario, Pagamento $pagamento): bool
    {
        return $usuario->rede_id === $pagamento->rede_id
            && $usuario->podeAcessarEmpresa($pagamento->empresa_id)
            && $usuario->can('pagamento.ver');
    }

    public function update(Usuario $usuario, Pagamento $pagamento): bool
    {
        return $usuario->rede_id === $pagamento->rede_id
            && $usuario->podeAcessarEmpresa($pagamento->empresa_id)
            && $usuario->can('pagamento.editar');
    }
}
