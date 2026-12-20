<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * 2FA e a exigencia da rede (ADR-0022): o bloqueio de quem ainda nao configurou quando a rede exige,
 * a redefinicao do 2FA de um usuario pelo Admin (alcada 403 e isolamento entre redes). Ligar e
 * desligar a exigencia mora em Seguranca > Configuracoes (ConfiguracoesDeSegurancaTest).
 */
class ExigirDoisFatoresTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    public function test_com_exigencia_quem_nao_configurou_e_levado_ao_perfil(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->actingAs($funcionario);

        $this->get(route('dashboard'))->assertRedirect(route('perfil.index', ['aba' => 'seguranca']));
        $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertOk()->assertSee('Sua rede exige');

        // Configurando pelo caminho liberado, o sistema abre.
        $this->post(route('perfil.dois-fatores.iniciar'))->assertRedirect();
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($funcionario), 'senha_2fa' => 'password']);

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_com_exigencia_o_aviso_aparece_uma_vez_e_sem_alerta_de_erro(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->actingAs($funcionario);

        // Regra da empresa nao e erro: o redirecionamento nao leva flash de erro (que viraria
        // faixa amarela + janela vermelha "Erro"); quem explica e o aviso da aba Seguranca.
        $this->get(route('clientes.index'))
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']))
            ->assertSessionMissing('erro');

        $html = $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Sua rede exige a verificação em duas etapas'));
        $this->assertStringContainsString('Configure abaixo para voltar a usar o sistema', $html);
    }

    public function test_com_exigencia_quem_comecou_a_configurar_ainda_ve_o_aviso(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->actingAs($funcionario);

        // Clicou em "Configurar" (QR na tela) e saiu sem confirmar: ao voltar, segue explicado.
        $this->post(route('perfil.dois-fatores.iniciar'))->assertRedirect();
        $this->get(route('clientes.index'))->assertRedirect(route('perfil.index', ['aba' => 'seguranca']));

        $html = $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Configure abaixo para voltar a usar o sistema'));
    }

    public function test_com_exigencia_chamada_ajax_recebe_403_em_json(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);

        $this->actingAs($funcionario)->getJson(route('clientes.buscar', ['q' => 'a']))
            ->assertForbidden()
            ->assertJsonPath('message', 'Sua rede exige a verificação em duas etapas. Configure-a no Meu Perfil para continuar.');
    }

    public function test_com_exigencia_quem_ja_tem_2fa_segue_normal(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_admin_redefine_o_2fa_de_um_usuario(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->ativarDoisFatores($funcionario);

        $this->get(route('usuarios.edit', $funcionario))->assertOk()->assertSee('Redefinir 2FA');

        $this->post(route('usuarios.redefinir-2fa', $funcionario))->assertRedirect(route('usuarios.edit', $funcionario));

        $this->assertFalse($funcionario->refresh()->temDoisFatoresAtivo());
    }

    public function test_admin_nao_redefine_usuario_de_outra_rede(): void
    {
        $outra = $this->criarRede('outra');
        $this->ativarDoisFatores($outra['usuario']);
        $this->criarRedeAutenticada();

        // RedeTrait no binding: o usuario da outra rede nem e encontrado.
        $this->post(route('usuarios.redefinir-2fa', $outra['usuario']))->assertNotFound();

        $this->assertTrue($outra['usuario']->refresh()->temDoisFatoresAtivo());
    }

    public function test_nao_admin_com_permissao_de_editar_nao_redefine(): void
    {
        $contexto = $this->criarRede();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->ativarDoisFatores($funcionario);

        $gerente = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');
        $gerente->givePermissionTo(['usuario.ver', 'usuario.editar']);

        $this->actingAs($gerente)->post(route('usuarios.redefinir-2fa', $funcionario))->assertForbidden();
        $this->assertTrue($funcionario->refresh()->temDoisFatoresAtivo());
    }

    /** O proprio 2FA se desliga no Meu Perfil, com senha — nao por este atalho. */
    public function test_admin_nao_redefine_o_proprio_2fa(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);

        $this->post(route('usuarios.redefinir-2fa', $contexto['usuario']))->assertForbidden();
        $this->assertTrue($contexto['usuario']->refresh()->temDoisFatoresAtivo());
    }

    /** Defesa em profundidade: a politica de seguranca nao entra por mass-assignment. */
    public function test_exigencia_nao_entra_por_mass_assignment(): void
    {
        $rede = (new Rede)->fill(['nome' => 'X', 'exigir_2fa' => true]);

        $this->assertNull($rede->exigir_2fa);
    }

    /**
     * Derrubar o 2FA de um Admin e tomar a conta de quem manda na rede: so o
     * suporte faz, pelo comando `usuarios:redefinir-2fa` (com motivo na auditoria).
     */
    public function test_admin_nao_redefine_o_2fa_de_outro_admin(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Admin');
        $this->ativarDoisFatores($outroAdmin);

        $this->post(route('usuarios.redefinir-2fa', $outroAdmin))->assertForbidden();
        $this->assertTrue($outroAdmin->refresh()->temDoisFatoresAtivo());
    }

    public function test_edicao_de_outro_admin_orienta_a_falar_com_o_suporte(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Admin');
        $this->ativarDoisFatores($outroAdmin);

        $this->get(route('usuarios.edit', $outroAdmin))
            ->assertOk()
            ->assertDontSee('Redefinir 2FA')
            ->assertSee('fale com o suporte');
    }

    // ---------------------------------------------------------------------
    // Contorno achado na revisao final: rebaixar -> redefinir -> promover.
    // ---------------------------------------------------------------------

    /** @return array{0: Usuario, 1: array<string, mixed>} */
    private function outroAdminComDoisFatores(): array
    {
        $contexto = $this->criarRedeAutenticada();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Admin');
        $this->ativarDoisFatores($outroAdmin);
        $this->garantirRole('Recepcao', $contexto['rede']);

        return [$outroAdmin, $contexto];
    }

    public function test_admin_nao_rebaixa_outro_admin_com_2fa_para_redefinir_e_promover_de_novo(): void
    {
        [$outroAdmin, $contexto] = $this->outroAdminComDoisFatores();

        $this->put(route('usuarios.update', $outroAdmin), [
            'nome' => $outroAdmin->nome,
            'email' => $outroAdmin->email,
            'papel' => 'Recepcao',
            'empresas' => [$contexto['empresa']->id],
        ])->assertForbidden();

        $this->assertTrue($outroAdmin->refresh()->hasRole('Admin'));
        $this->post(route('usuarios.redefinir-2fa', $outroAdmin))->assertForbidden();
        $this->assertTrue($outroAdmin->refresh()->temDoisFatoresAtivo());
    }

    public function test_editar_outro_admin_com_2fa_mantendo_o_perfil_continua_permitido(): void
    {
        [$outroAdmin] = $this->outroAdminComDoisFatores();

        $this->put(route('usuarios.update', $outroAdmin), [
            'nome' => 'Nome Novo',
            'email' => $outroAdmin->email,
            'papel' => 'Admin',
        ])->assertRedirect(route('usuarios.index'));

        $this->assertSame('Nome Novo', $outroAdmin->refresh()->nome);
    }

    public function test_rebaixar_admin_sem_2fa_continua_permitido(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Admin');
        $this->garantirRole('Recepcao', $contexto['rede']);

        $this->put(route('usuarios.update', $outroAdmin), [
            'nome' => $outroAdmin->nome,
            'email' => $outroAdmin->email,
            'papel' => 'Recepcao',
            'empresas' => [$contexto['empresa']->id],
        ])->assertRedirect(route('usuarios.index'));

        $this->assertTrue($outroAdmin->refresh()->hasRole('Recepcao'));
    }

    public function test_form_de_outro_admin_com_2fa_trava_o_perfil(): void
    {
        [$outroAdmin] = $this->outroAdminComDoisFatores();

        $this->get(route('usuarios.edit', $outroAdmin))
            ->assertOk()
            ->assertSee('data-papel-travado', false)
            ->assertSee('<input type="hidden" name="papel" value="Admin">', false);
    }
}
