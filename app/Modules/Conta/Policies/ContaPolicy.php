<?php

declare(strict_types=1);

namespace App\Modules\Conta\Policies;

use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Usuario\Models\Usuario;

class ContaPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('conta.ver');
    }

    public function view(Usuario $usuario, Conta $conta): bool
    {
        return $this->mesmaRedeEEmpresa($usuario, $conta) && $usuario->can('conta.ver');
    }

    public function create(Usuario $usuario): bool
    {
        return $usuario->can('conta.criar');
    }

    public function update(Usuario $usuario, Conta $conta): bool
    {
        return $this->mesmaRedeEEmpresa($usuario, $conta) && $usuario->can('conta.editar');
    }

    public function delete(Usuario $usuario, Conta $conta): bool
    {
        return $this->mesmaRedeEEmpresa($usuario, $conta) && $usuario->can('conta.excluir');
    }

    /**
     * Excluir uma exportacao do extrato: quem a gerou ou quem pode editar a conta. Ver o
     * extrato (`conta.ver`) basta para exportar e baixar, mas nao para apagar o arquivo
     * pedido por outra pessoa.
     */
    public function excluirExportacao(Usuario $usuario, Conta $conta, Exportacao $exportacao): bool
    {
        return $this->view($usuario, $conta)
            && $exportacao->conta_id === $conta->id
            && ($exportacao->usuario_id === $usuario->id || $usuario->can('conta.editar'));
    }

    private function mesmaRedeEEmpresa(Usuario $usuario, Conta $conta): bool
    {
        return $usuario->rede_id === $conta->rede_id
            && $usuario->podeAcessarEmpresa($conta->empresa_id);
    }
}
