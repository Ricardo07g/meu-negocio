<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\{AgendamentoFactory, ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Tela de venda remodelada (spec 2026-12-22, secao 8): carrinho com tabela, cobrado e desconto,
 * resumo com o limite de quem vende e a faixa do rodape. O comportamento (contas, barra, botao
 * travado) e de JS e se prova por clique real; aqui, que a tela entrega o que o JS precisa.
 */
class TelaDeVendaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRedeAutenticada();
    }

    private function vendedorComLimite(float $limite): void
    {
        $perfil = $this->garantirRole('Vendedor', $this->ctx['rede']);
        $perfil->syncPermissions(['agendamento.ver', 'agendamento.criar', 'agendamento.editar']);
        $perfil->forceFill(['limite_desconto' => $limite])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Vendedor'));
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
    }

    public function test_tela_tem_resumo_carrinho_e_rodape(): void
    {
        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('Resumo da venda')
            ->assertSee('id="resumoVenda"', false)
            ->assertSee('data-rodape-venda', false)
            ->assertSee('Incluir produto')
            ->assertSee('Adicionar forma de recebimento')
            ->assertSee('name="valor_cobrado"', false)
            ->assertSee('Valor cobrado (R$)')
            ->assertSee('Salvar venda');
    }

    public function test_carrinho_nao_tem_mais_campos_de_desconto_e_acrescimo(): void
    {
        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertDontSee('Vl. unit.')
            ->assertDontSee('id="carrinhoDescontos"', false)
            ->assertDontSee('id="carrinhoAcrescimos"', false);
    }

    public function test_admin_vai_para_o_js_sem_limite(): void
    {
        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('limiteDesconto: null', false);
    }

    public function test_vendedor_vai_para_o_js_com_o_limite_do_perfil(): void
    {
        $this->vendedorComLimite(7.5);

        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('limiteDesconto: 7.5', false);
    }

    public function test_carrinho_volta_com_tabela_e_cobrado_apos_erro(): void
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'valor_venda' => 45.00, 'nome' => 'Shampoo 300ml']);

        $this->withSession(['_old_input' => [
            'tipo_venda' => 'produto',
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 2, 'valor_cobrado' => '40.00']],
        ]])->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('"valor_tabela":45', false)
            ->assertSee('"valor_cobrado":40', false);
    }

    public function test_cobranca_nao_tem_valor_cobrado(): void
    {
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 150.00]);
        $agendamento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $this->ctx['rede']->id,
            'empresa_id' => $this->ctx['empresa']->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->ctx['usuario']->id,
        ]);

        $html = $this->get(route('vendas.create', ['agendamento' => $agendamento->id]))
            ->assertOk()
            ->assertSee('Resumo da venda')
            ->assertSee('data-cobranca', false)
            ->getContent();

        // Na cobranca o valor e o do cadastro: o campo "Valor cobrado" sai da tela.
        $this->assertMatchesRegularExpression('/id="valorCobradoUnicoWrap"\s+hidden/', $html);
    }

    public function test_venda_normal_mostra_o_valor_cobrado(): void
    {
        $html = $this->get(route('vendas.create'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/id="valorCobradoUnicoWrap"\s+hidden/', $html);
    }
}
