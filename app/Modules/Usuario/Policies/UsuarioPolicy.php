<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Policies;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Access\Response;

class UsuarioPolicy
{
    public function viewAny(Usuario $usuario): bool
    {
        return $usuario->can('usuario.ver');
    }

    /**
     * `$papel`: o perfil escolhido no cadastro — o Admin, e perfil que da ou aprova desconto, so
     * um Admin atribui.
     */
    public function create(Usuario $usuario, ?string $papel = null): bool
    {
        return $usuario->can('usuario.criar')
            && $this->podeAtribuir($usuario, $papel)
            && ($papel === null || $this->podeMexerNoDesconto($usuario, null, $papel));
    }

    public function update(Usuario $usuario, Usuario $alvo): bool
    {
        return $usuario->rede_id === $alvo->rede_id
            && $usuario->can('usuario.editar')
            && $this->alcanca($usuario, $alvo)
            && $this->podeMexerEm($usuario, $alvo);
    }

    /**
     * O perfil Admin da acesso total a rede: so quem ja e Admin o entrega (ao criar ou
     * ao editar). Tambem decide se o formulario oferece a opcao.
     */
    public function atribuirAdmin(Usuario $usuario): bool
    {
        return $usuario->hasRole(PerfilAcesso::ADMIN);
    }

    /**
     * Quem enxerga quem.
     *
     * A regra anterior era `podeAcessarEmpresa($alvo->empresa_id)`, e isso
     * quebrava por dois motivos ao mesmo tempo:
     *
     * 1. **`usuarios.empresa_id` é preferência, não barreira de tenancy.** Ele
     *    guarda a empresa default ao logar; o conjunto real de acesso é o pivot
     *    `empresa_usuario`. Autorizar por ele é medir a régua errada.
     * 2. **Ele costuma ser nulo.** O formulário de usuário nem tem esse campo —
     *    só os checkboxes do pivot —, então todo funcionário criado pela tela
     *    nascia com `empresa_id = null`. E `podeAcessarEmpresa(null)` devolve
     *    `false` ANTES de checar o papel: nem o Admin conseguia editar, e o 403
     *    aparecia justamente em quem tem acesso a tudo.
     *
     * Usuario é rede-level (não usa `EmpresaTrait`): a fronteira é a rede, já
     * garantida acima. Aqui sobra o recorte entre colegas — um gerente de
     * unidade não mexe em quem não é da unidade dele.
     */
    private function alcanca(Usuario $usuario, Usuario $alvo): bool
    {
        if ($usuario->hasRole(PerfilAcesso::ADMIN)) {
            return true;
        }

        $empresasDoAlvo = $alvo->empresas()->pluck('empresas.id')
            ->merge(array_filter([$alvo->empresa_id]))
            ->unique();

        // Alvo sem empresa nenhuma (nem pivot, nem default) só o Admin alcança:
        // não há unidade em comum para justificar o acesso.
        return $empresasDoAlvo->contains(fn ($id) => $usuario->podeAcessarEmpresa((int) $id));
    }

    /**
     * Zerar o 2FA de outro usuario (perdeu o celular) desliga um fator de
     * autenticacao dele: so o Admin, so dentro da rede, nunca de si mesmo (o
     * proprio 2FA se desliga no Meu Perfil, com senha) e **nunca de outro Admin** —
     * somado a trocar e-mail e senha, seria tomar a conta de quem manda na rede.
     * O 2FA de um Admin so o suporte redefine (comando `usuarios:redefinir-2fa`).
     */
    public function redefinirDoisFatores(Usuario $usuario, Usuario $alvo): bool
    {
        return $usuario->rede_id === $alvo->rede_id
            && $usuario->id !== $alvo->id
            && $usuario->hasRole('Admin')
            && ! $alvo->hasRole('Admin');
    }

    /**
     * Rebaixar um Admin que tem 2FA ativo e coisa do suporte: senao o caminho
     * rebaixar -> redefinir o 2FA (alvo ja nao e Admin) -> promover de novo com
     * senha nova contornaria o `redefinirDoisFatores` e tomaria a conta. Manter o
     * papel (editar nome/e-mail) e rebaixar quem nao tem 2FA seguem permitidos.
     */
    public function alterarPapel(Usuario $usuario, Usuario $alvo, string $novoPapel): Response
    {
        if (! $this->podeAtribuir($usuario, $novoPapel) || ! $this->podeMexerEm($usuario, $alvo)) {
            return Response::deny('Somente um administrador atribui ou altera o perfil Admin.');
        }

        if (! $this->podeMexerNoDesconto($usuario, $alvo, $novoPapel)) {
            return Response::deny('Somente um administrador dá ou tira perfil que dá ou aprova desconto.');
        }

        $rebaixaAdminProtegido = $usuario->id !== $alvo->id
            && $novoPapel !== 'Admin'
            && $alvo->hasRole('Admin')
            && $alvo->temDoisFatoresAtivo();

        return $rebaixaAdminProtegido
            ? Response::deny('Este administrador usa verificação em duas etapas: para mudar o perfil dele, fale com o suporte.')
            : Response::allow();
    }

    /**
     * Senha e e-mail de quem da ou aprova desconto: so um Admin ou a propria pessoa troca (ADR-0040), a
     * mesma alcada do perfil dele (`alterarPapel`). O resto do cadastro segue em `update`.
     */
    public function trocarAcesso(Usuario $usuario, Usuario $alvo): Response
    {
        $protegido = $alvo->roles->contains(fn (mixed $perfil): bool => $perfil instanceof PerfilAcesso && $perfil->temPoderSobreDesconto());

        return ! $protegido || $usuario->id === $alvo->id || $usuario->hasRole(PerfilAcesso::ADMIN)
            ? Response::allow()
            : Response::deny('Somente um administrador troca a senha ou o e-mail de quem dá ou aprova desconto.');
    }

    /** Mesma alcada da edicao: so colegas de unidade, e um Admin so por outro Admin. */
    public function delete(Usuario $usuario, Usuario $alvo): bool
    {
        return $usuario->rede_id === $alvo->rede_id
            && $usuario->can('usuario.excluir')
            && $this->alcanca($usuario, $alvo)
            && $this->podeMexerEm($usuario, $alvo);
    }

    /**
     * Perfil que da ou aprova desconto tem poder sobre dinheiro (spec 2026-12-22, secao 9): quem nao
     * e Admin nao o da (nem a si mesmo) nem o tira de alguem. Manter o perfil que o alvo ja tem
     * — editar nome, e-mail, unidades — segue permitido. O `syncRoles` da edicao troca TODOS os
     * perfis pelo novo: qualquer perfil com esse poder que o alvo tenha e nao seja o novo sairia.
     */
    private function podeMexerNoDesconto(Usuario $usuario, ?Usuario $alvo, string $novoPapel): bool
    {
        if ($usuario->hasRole(PerfilAcesso::ADMIN)) {
            return true;
        }

        $perfisDoAlvo = $alvo === null ? collect() : $alvo->roles;

        $tiraPoder = $perfisDoAlvo->contains(
            fn (mixed $perfil): bool => $perfil instanceof PerfilAcesso && $perfil->temPoderSobreDesconto() && $perfil->name !== $novoPapel,
        );

        $daPoder = $novoPapel !== ''
            && ! $perfisDoAlvo->contains(fn (mixed $perfil): bool => $perfil->name === $novoPapel)
            && PerfilAcesso::temPoderSobreDescontoNaRede((int) $usuario->rede_id, $novoPapel);

        return ! $tiraPoder && ! $daPoder;
    }

    /** Qualquer grafia de "admin" conta como o perfil Admin (nome reservado, ADR-0025). */
    private function podeAtribuir(Usuario $usuario, ?string $papel): bool
    {
        return $papel === null || ! PerfilAcesso::nomeReservado($papel) || $this->atribuirAdmin($usuario);
    }

    /**
     * Um Admin (dados, senha, perfil ou exclusao) so e alcancado por outro Admin: a conta de
     * quem tem acesso total a rede fica na alcada de quem tem o mesmo acesso.
     */
    private function podeMexerEm(Usuario $usuario, Usuario $alvo): bool
    {
        return ! $alvo->hasRole(PerfilAcesso::ADMIN) || $usuario->hasRole(PerfilAcesso::ADMIN);
    }
}
