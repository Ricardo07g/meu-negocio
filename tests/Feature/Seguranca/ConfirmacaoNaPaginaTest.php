<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Conta\Models\Conta;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\{DoisFatores, LigaConfirmacao};
use Tests\TestCase;

/**
 * Confirmar sem sair da pagina (ADR-0038): a pagina pergunta se precisa (`identidade.situacao`),
 * confirma por JSON e reenvia o formulario intacto. O servidor continua sendo a barreira.
 */
class ConfirmacaoNaPaginaTest extends TestCase
{
    use DoisFatores, LigaConfirmacao, RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
    }

    private function situacao(string $partes): TestResponse
    {
        return $this->getJson(route('identidade.situacao', ['partes' => $partes]));
    }

    private function ligar(MetodoDeConfirmacao $metodo = MetodoDeConfirmacao::SenhaOuCodigo, int $minutos = 15): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios], $metodo, $minutos);
        $this->admin->unsetRelation('rede');
    }

    // ── Situacao ──────────────────────────────────────────────────────────

    public function test_item_desligado_nao_precisa(): void
    {
        $this->situacao('usuarios')->assertOk()->assertJson(['precisa' => false]);
    }

    public function test_parte_marcada_sem_2fa_pede_a_senha_de_5_minutos(): void
    {
        $this->ligar();

        $this->situacao('usuarios')->assertOk()->assertJson(['precisa' => true, 'forma' => 'senha', 'minutos' => 5]);
        $this->situacao('perfis')->assertOk()->assertJson(['precisa' => false]);
    }

    public function test_parte_marcada_com_2fa_pede_o_codigo_na_validade_da_rede(): void
    {
        $this->ativarDoisFatores($this->admin);
        $this->ligar(minutos: 30);

        $this->situacao('usuarios')->assertOk()->assertJson(['precisa' => true, 'forma' => 'codigo', 'minutos' => 30]);
    }

    public function test_so_codigo_sem_2fa_manda_configurar(): void
    {
        $this->ligar(MetodoDeConfirmacao::SoCodigo);

        $this->situacao('usuarios')->assertOk()->assertJson([
            'precisa' => true,
            'forma' => 'configurar_2fa',
            'perfil_url' => route('perfil.index', ['aba' => 'seguranca']),
        ]);
    }

    public function test_qualquer_parte_marcada_basta(): void
    {
        $this->ligar();

        $this->situacao('perfis,usuarios')->assertOk()->assertJson(['precisa' => true]);
        $this->situacao('qualquer')->assertOk()->assertJson(['precisa' => false]);
    }

    public function test_situacao_exige_login(): void
    {
        auth()->logout();

        $this->situacao('usuarios')->assertUnauthorized();
    }

    // ── Confirmar por JSON ────────────────────────────────────────────────

    public function test_confirmar_em_json_abre_a_janela_sem_sair_da_pagina(): void
    {
        $this->ligar();

        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertOk()
            ->assertExactJson(['confirmada' => true]);

        $this->situacao('usuarios')->assertJson(['precisa' => false]);
    }

    public function test_confirmar_em_json_erro_traz_as_tentativas_restantes(): void
    {
        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valor' => 'Senha incorreta.'])
            ->assertJsonPath('restantes', 4);
    }

    public function test_confirmar_em_json_codigo_ja_usado_nao_conta(): void
    {
        $this->ativarDoisFatores($this->admin);
        $codigo = $this->codigoAtual($this->admin);
        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => $codigo])->assertOk();

        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => $codigo])
            ->assertUnprocessable()
            ->assertJsonPath('restantes', null);
    }

    public function test_confirmar_em_json_quinto_erro_encerra_com_401(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(route('identidade.confirmar.enviar'), ['valor' => 'errada'])->assertUnprocessable();
        }

        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertUnauthorized()
            ->assertJsonPath('encerrada', true);

        $this->assertGuest();
    }

    // ── Formularios ───────────────────────────────────────────────────────

    public function test_formularios_levam_a_parte_certa(): void
    {
        $comum = $this->criarUsuarioComum($this->rede, $this->empresa, 'Recepcao');
        $outroAdmin = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);

        $this->get(route('usuarios.create'))->assertOk()
            ->assertSee('data-confirmar-identidade="usuarios" data-confirmar-se-admin', false)
            ->assertSee('data-perfil-admin', false);
        $this->get(route('usuarios.edit', $comum))->assertOk()
            ->assertSee('data-confirmar-identidade="usuarios" data-confirmar-se-admin', false);
        $this->get(route('usuarios.edit', $outroAdmin))->assertOk()
            ->assertSee('data-confirmar-identidade="contas_admin"', false);
        $this->get(route('perfis-acesso.create'))->assertOk()
            ->assertSee('data-confirmar-identidade="perfis"', false);

        $lista = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#action="'.preg_quote(route('usuarios.destroy', $comum), '#').'"[^>]*data-confirmar-identidade="usuarios"#', $lista);
        $this->assertMatchesRegularExpression('#action="'.preg_quote(route('usuarios.destroy', $outroAdmin), '#').'"[^>]*data-confirmar-identidade="contas_admin"#', $lista);
    }

    public function test_exportar_o_extrato_confirma_na_janela(): void
    {
        // O pedido do extrato (POST) segue a confirmacao normal: a janela guarda o periodo digitado.
        $conta = Conta::where('empresa_id', $this->empresa->id)->where('eh_caixa_padrao', true)->firstOrFail();

        $html = (string) $this->get(route('contas.extrato', $conta))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#action="'.preg_quote(route('contas.exportar', $conta), '#').'"[^>]*data-confirmar-identidade="exportacoes"#', $html);
    }

    // ── Tela de confirmacao ───────────────────────────────────────────────

    public function test_entries_da_janela_e_do_interruptor_estao_no_vite(): void
    {
        // O layout admin carrega a janela em toda tela (@vite): sem a entry, toda pagina cai. A suite
        // roda com withoutVite() e nao perceberia.
        $vite = (string) file_get_contents(base_path('vite.config.js'));

        $this->assertStringContainsString("'resources/js/confirmar-identidade.js'", $vite);
        $this->assertStringContainsString("'resources/js/usuarios-ativo.js'", $vite);
    }

    public function test_tela_com_senha_mostra_o_incentivo_ao_codigo(): void
    {
        $this->ligarConfirmacao($this->rede, minutos: 60);

        $this->get(route('identidade.confirmar'))->assertOk()
            ->assertSee('Com o código do celular, você fica liberado por 1 hora.')
            ->assertSee('Configurar no Meu Perfil');
    }

    public function test_tela_com_codigo_nao_mostra_o_incentivo(): void
    {
        $this->ativarDoisFatores($this->admin);

        $this->get(route('identidade.confirmar'))->assertOk()
            ->assertDontSee('Com o código do celular, você fica liberado');
    }
}
