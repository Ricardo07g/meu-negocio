<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Policies;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;

class PerfilAcessoPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('papel.ver');
    }

    public function view(Usuario $usuario, PerfilAcesso $perfil): bool
    {
        // Defesa em profundidade alem do escopo: so o perfil da propria rede ou o Admin de sistema.
        return $usuario->can('papel.ver')
            && ($this->daRedeDoUsuario($usuario, $perfil) || $this->ehAdminDeSistema($perfil));
    }

    public function create(Usuario $usuario): bool
    {
        return $usuario->can('papel.criar');
    }

    public function update(Usuario $usuario, PerfilAcesso $perfil): bool
    {
        // Perfil de sistema (Admin) e somente leitura; perfil de outra rede nunca e editavel.
        return $usuario->can('papel.editar') && $this->daRedeDoUsuario($usuario, $perfil);
    }

    public function delete(Usuario $usuario, PerfilAcesso $perfil): bool
    {
        // Perfil de sistema (Admin) nunca e excluido; perfil de outra rede tampouco.
        return $usuario->can('papel.excluir') && $this->daRedeDoUsuario($usuario, $perfil);
    }

    /**
     * O limite de desconto e a permissao de aprovar o dos outros dao poder sobre dinheiro: so o
     * Admin de sistema mexe nos dois (spec 2026-12-22, secao 9). Quem tem `papel.editar` sem ser
     * Admin segue com o nome e as outras permissoes.
     */
    public function alterarPoderSobreDesconto(Usuario $usuario): bool
    {
        return $usuario->ehAdminDoSistema();
    }

    private function daRedeDoUsuario(Usuario $usuario, PerfilAcesso $perfil): bool
    {
        return $perfil->rede_id !== null && (int) $perfil->rede_id === (int) $usuario->rede_id;
    }

    private function ehAdminDeSistema(PerfilAcesso $perfil): bool
    {
        return $perfil->rede_id === null && $perfil->name === PerfilAcesso::ADMIN;
    }
}
