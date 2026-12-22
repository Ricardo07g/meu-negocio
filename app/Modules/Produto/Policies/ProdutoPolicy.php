<?php

declare(strict_types=1);

namespace App\Modules\Produto\Policies;

use App\Modules\Produto\Models\Produto;
use App\Modules\Usuario\Models\Usuario;

class ProdutoPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('produto.ver');
    }

    public function view(Usuario $usuario, Produto $produto): bool
    {
        return $usuario->rede_id === $produto->rede_id && $usuario->can('produto.ver');
    }

    /**
     * Busca AJAX de produtos. Alem do cadastro, ela alimenta o carrinho da tela de venda, que
     * exige `agendamento.criar`: libera tambem a quem pode vender.
     */
    public function buscar(Usuario $usuario): bool
    {
        return $usuario->canAny(['produto.ver', 'agendamento.criar']);
    }

    public function create(Usuario $usuario): bool
    {
        return $usuario->can('produto.criar');
    }

    public function update(Usuario $usuario, Produto $produto): bool
    {
        return $usuario->rede_id === $produto->rede_id && $usuario->can('produto.editar');
    }

    public function delete(Usuario $usuario, Produto $produto): bool
    {
        return $usuario->rede_id === $produto->rede_id && $usuario->can('produto.excluir');
    }
}
