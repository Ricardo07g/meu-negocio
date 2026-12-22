<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Spatie\Permission\PermissionRegistrar;

/**
 * Autentica como um funcionario da rede cujo perfil tem SO as permissoes informadas.
 *
 * Para os testes de "o que este perfil alcanca": o perfil e da rede (ADR-0025), o usuario
 * fica vinculado a empresa pelo pivot e a sessao recebe a empresa como o middleware faria.
 * Cada chamada cria um perfil proprio, entao dois usuarios no mesmo teste nao se misturam.
 */
trait EntraComPermissoes
{
    /**
     * @param  array{rede: Rede, empresa: Empresa}  $contexto
     * @param  list<string>  $permissoes
     */
    protected function entrarComPermissoes(array $contexto, array $permissoes): Usuario
    {
        $usuario = $this->usuarioComPermissoes($contexto, $permissoes);

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        return $usuario;
    }

    /**
     * @param  array{rede: Rede, empresa: Empresa}  $contexto
     * @param  list<string>  $permissoes
     */
    protected function usuarioComPermissoes(array $contexto, array $permissoes): Usuario
    {
        $nome = 'Perfil restrito '.uniqid();
        $this->garantirRole($nome, $contexto['rede'])->syncPermissions($permissoes);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], $nome);
    }
}
