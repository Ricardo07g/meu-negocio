<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Conta\Models\Conta;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\{ComputadorAutorizado, ConfirmacaoDeIdentidade};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\{CriaTenant, DoisFatores, LigaConfirmacao};
use Tests\TestCase;

/**
 * "Confirme que e voce" onde a rede escolheu (ADR-0038): por padrao nada pede; cada parte marcada
 * pede ao gravar; tres excecoes pedem sempre (trocar o e-mail, suspeita, aprovar computador).
 */
class ConfirmacaoPorParteTest extends TestCase
{
    use CriaTenant, DoisFatores, LigaConfirmacao, RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    private Usuario $comum;

    protected function setUp(): void
    {
        parent::setUp();

        // As partes da rede valem com a chave do ambiente em qualquer valor; as excecoes por rota so com `ativo`.
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
        $this->comum = $this->criarUsuarioComum($this->rede, $this->empresa, 'Recepcao');
    }

    private function excluir(Usuario $alvo): TestResponse
    {
        return $this->delete(route('usuarios.destroy', $alvo));
    }

    /** @param  'senha'|'codigo'  $por */
    private function comJanela(string $por): static
    {
        return $this->withSession([
            ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp,
            ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR => $por,
        ]);
    }

    // ── Gestao de usuarios e contas de Admin ──────────────────────────────

    public function test_item_desligado_gestao_de_usuarios_nao_pede(): void
    {
        $this->excluir($this->comum)->assertRedirect(route('usuarios.index'));

        $this->assertNull(Usuario::find($this->comum->id));
    }

    public function test_parte_usuarios_marcada_pede_ao_gravar(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->excluir($this->comum)->assertRedirect(route('identidade.confirmar'));

        $this->assertNotNull(Usuario::find($this->comum->id));
    }

    public function test_parte_desmarcada_nao_pede(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::Exportacoes, ParteDaConfirmacao::PerfisDeAcesso]);

        $this->excluir($this->comum)->assertRedirect(route('usuarios.index'));
    }

    public function test_abrir_novo_e_editar_nunca_pede(): void
    {
        $this->ligarConfirmacao($this->rede);

        $this->get(route('usuarios.create'))->assertOk();
        $this->get(route('usuarios.edit', $this->comum))->assertOk();
        $this->get(route('perfis-acesso.create'))->assertOk();
    }

    public function test_perfis_de_acesso_pedem_pela_propria_parte(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::PerfisDeAcesso]);

        $this->post(route('perfis-acesso.store'), ['name' => 'Caixa'])->assertRedirect(route('identidade.confirmar'));
        $this->excluir($this->comum)->assertRedirect(route('usuarios.index'));
    }

    public function test_mexer_em_admin_pede_pela_parte_contas_de_admin(): void
    {
        $outroAdmin = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::ContasDeAdmin]);

        $this->excluir($outroAdmin)->assertRedirect(route('identidade.confirmar'));
        $this->excluir($this->comum)->assertRedirect(route('usuarios.index'));
    }

    public function test_so_gestao_de_usuarios_marcada_nao_pede_para_mexer_em_admin(): void
    {
        $outroAdmin = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->excluir($outroAdmin)->assertRedirect(route('usuarios.index'));
    }

    public function test_dar_perfil_admin_pede_mesmo_so_com_contas_de_admin(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::ContasDeAdmin]);

        $this->put(route('usuarios.update', $this->comum), ['nome' => 'Bia', 'email' => $this->comum->email, 'papel' => PerfilAcesso::ADMIN])
            ->assertRedirect(route('identidade.confirmar'));
        $this->assertFalse($this->comum->refresh()->ehAdminDoSistema());

        // O mesmo formulario sem dar o Admin segue para a gravacao (e a validacao).
        $resposta = $this->from(route('usuarios.edit', $this->comum))
            ->put(route('usuarios.update', $this->comum), ['nome' => 'Bia', 'email' => $this->comum->email, 'papel' => 'Recepcao']);
        $this->assertNotSame(route('identidade.confirmar'), $resposta->headers->get('Location'));
    }

    // ── Metodo ─────────────────────────────────────────────────────────────

    public function test_so_codigo_sem_2fa_leva_a_tela_que_explica_e_nao_ao_codigo(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios], MetodoDeConfirmacao::SoCodigo);

        $this->excluir($this->comum)->assertRedirect(route('seguranca.exige-2fa'));
        $this->deleteJson(route('usuarios.destroy', $this->comum))
            ->assertForbidden()
            ->assertJson(['exige_2fa' => true, 'perfil_url' => route('perfil.index', ['aba' => 'seguranca'])]);

        $this->get(route('seguranca.exige-2fa'))
            ->assertOk()
            ->assertSee('Sua rede pede o código do celular para esta ação')
            ->assertSee('Configurar agora');
        $this->assertNotNull(Usuario::find($this->comum->id));
    }

    public function test_so_codigo_a_janela_aberta_com_senha_nao_serve(): void
    {
        $this->ativarDoisFatores($this->admin);
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios], MetodoDeConfirmacao::SoCodigo);

        $this->comJanela('senha')->excluir($this->comum)->assertRedirect(route('identidade.confirmar'));
        $this->comJanela('codigo')->excluir($this->comum)->assertRedirect(route('usuarios.index'));
    }

    public function test_senha_ou_codigo_a_janela_aberta_com_senha_serve(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->comJanela('senha')->excluir($this->comum)->assertRedirect(route('usuarios.index'));
    }

    public function test_janela_vencida_entre_abrir_e_salvar_cai_na_tela_de_hoje(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);
        $this->comJanela('senha');

        $this->travel(6)->minutes();

        $this->from(route('usuarios.index'))->excluir($this->comum)->assertRedirect(route('identidade.confirmar'));
        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertRedirect(route('usuarios.index'));
        $this->assertNotNull(Usuario::find($this->comum->id), 'a acao nao segue sozinha: a pessoa repete');
    }

    // ── Exportacoes ───────────────────────────────────────────────────────

    public function test_exportacoes_desligada_exporta_sem_pedir(): void
    {
        Bus::fake();
        $conta = Conta::where('empresa_id', $this->empresa->id)->where('eh_caixa_padrao', true)->firstOrFail();

        $this->post(route('contas.exportar', $conta), ['de' => '2026-07-01', 'ate' => '2026-07-31', 'formato' => 'csv'])
            ->assertRedirect()
            ->assertSessionHas('sucesso');
    }

    public function test_exportacoes_marcada_pede(): void
    {
        Bus::fake();
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::Exportacoes]);
        $conta = Conta::where('empresa_id', $this->empresa->id)->where('eh_caixa_padrao', true)->firstOrFail();

        $this->post(route('contas.exportar', $conta), ['de' => '2026-07-01', 'ate' => '2026-07-31', 'formato' => 'csv'])
            ->assertRedirect(route('identidade.confirmar'));
    }

    // ── Excecoes sempre ligadas ───────────────────────────────────────────

    public function test_trocar_email_sempre_pede_e_aceita_senha_mesmo_com_so_codigo(): void
    {
        $this->ligarConfirmacao($this->rede, metodo: MetodoDeConfirmacao::SoCodigo);

        $this->post(route('perfil.atualizar'), ['nome' => 'Ana', 'email' => 'nova@teste.com'])
            ->assertRedirect(route('identidade.confirmar'));
        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])->assertRedirect();

        $this->post(route('perfil.atualizar'), ['nome' => 'Ana', 'email' => 'nova@teste.com'])
            ->assertRedirect(route('verificacao.aviso'));
        $this->assertSame('nova@teste.com', $this->admin->refresh()->email);
    }

    public function test_suspeita_com_so_codigo_aceita_senha(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        $this->ligarConfirmacao($this->rede, metodo: MetodoDeConfirmacao::SoCodigo);

        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true])
            ->get(route('dashboard'))->assertRedirect(route('identidade.confirmar'));
        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])->assertRedirect();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_aprovar_computador_segue_o_metodo_do_item(): void
    {
        $pedido = $this->pedidoDeComputador();

        // Item desligado: a regra padrao (a senha de quem nao tem 2FA serve).
        $this->comCracha()->post(route('seguranca.computadores.aprovar', $pedido))->assertRedirect(route('identidade.confirmar'));

        // Ligado com "so o codigo": sem 2FA, a tela que explica.
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::Exportacoes], MetodoDeConfirmacao::SoCodigo);
        $this->actingAs($this->admin->fresh());
        $this->comCracha()->post(route('seguranca.computadores.aprovar', $pedido))->assertRedirect(route('seguranca.exige-2fa'));
        $this->comJanela('senha')->comCracha()->post(route('seguranca.computadores.aprovar', $pedido))->assertRedirect(route('seguranca.exige-2fa'));
    }

    public function test_ambiente_desligado_solta_email_e_computador_mas_nao_as_partes(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);
        $pedido = $this->pedidoDeComputador();
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->comCracha()->post(route('perfil.atualizar'), ['nome' => 'Ana', 'email' => 'nova@teste.com'])->assertRedirect(route('verificacao.aviso'));
        $this->admin->forceFill(['email_verified_at' => now()])->saveQuietly();
        $this->actingAs($this->admin->fresh());
        $this->comCracha()->from(route('seguranca.computadores'))->post(route('seguranca.computadores.aprovar', $pedido))
            ->assertRedirect(route('seguranca.computadores'))->assertSessionHas('sucesso');
        $this->comCracha()->excluir($this->comum)->assertRedirect(route('identidade.confirmar'));
    }

    public function test_trocar_a_senha_no_perfil_nao_pede_confirmacao(): void
    {
        $this->ligarConfirmacao($this->rede);

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ])->assertRedirect(route('perfil.index'));
    }

    // ── Isolamento ────────────────────────────────────────────────────────

    public function test_isolamento_o_item_ligado_na_rede_a_nao_vale_na_rede_b(): void
    {
        $this->ligarConfirmacao($this->rede);
        auth()->logout();
        ['rede' => $redeB, 'empresa' => $empresaB, 'usuario' => $adminB] = $this->criarRede('b');
        $comumB = $this->criarUsuarioComum($redeB, $empresaB, 'Recepcao');

        $this->actingAs($adminB);
        session(['empresas_atuais' => [$empresaB->id]]);

        $this->excluir($comumB)->assertRedirect(route('usuarios.index'));
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    private string $cracha = '';

    /** Liga o computador autorizado, autoriza o navegador do Admin e abre um pedido da recepcao. */
    private function pedidoDeComputador(): AutorizacaoDeComputador
    {
        $this->cracha = Str::random(40);
        $this->rede->forceFill(['computador_autorizado' => true])->save();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->cracha)->create(['usuario_id' => $this->admin->id, 'nome' => 'Escritório']);

        return AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $this->comum->id, 'nome' => 'Recepção']);
    }

    private function comCracha(): static
    {
        return $this->withCookie(ComputadorAutorizado::COOKIE, $this->cracha);
    }
}
