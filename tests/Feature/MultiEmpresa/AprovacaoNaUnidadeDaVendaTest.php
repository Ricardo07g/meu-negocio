<?php

declare(strict_types=1);

namespace Tests\Feature\MultiEmpresa;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Modules\Conta\Services\ContaService;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\FormaPagamento\Services\FormaPagamentoService;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaProduto};
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use Database\Factories\{ClienteFactory, ProdutoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * O pedido e da unidade ESCOLHIDA na venda, nao da unidade padrao de quem vende: e ela que decide
 * quem aprova e onde a aprovacao vale (ADR-0040). Vendedor de duas unidades, pelas rotas.
 */
class AprovacaoNaUnidadeDaVendaTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private Empresa $filial;

    private Usuario $gerenteDaFilial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarLoja();
        $rede = $this->loja['rede'];
        $this->filial = $this->criarEmpresaExtra($rede->id, 'Filial');
        app(ContaService::class)->semearPadrao($rede->id, $this->filial->id);
        app(FormaPagamentoService::class)->semearPadrao($rede->id, $this->filial->id);
        $this->gerenteDaFilial = $this->criarUsuarioComum($rede, $this->filial, 'Gerente');
        $this->vendedor->empresas()->attach($this->filial->id, ['rede_id' => $rede->id]);
    }

    /** @return array<string, mixed> */
    private function vendaNa(Empresa $unidade): array
    {
        $pix = FormaPagamento::withoutGlobalScopes()->where('empresa_id', $unidade->id)->where('tipo', 'pix')->firstOrFail();

        return $this->vendaDeProduto([
            'empresa_id' => $unidade->id,
            'recebimentos' => [['forma_pagamento_id' => $pix->id, 'valor' => 210]],
        ]);
    }

    private function vendedorNasDuas(): void
    {
        $this->entrarComo($this->vendedor, [$this->loja['empresa']->id, $this->filial->id]);
    }

    private function pedidoNa(Empresa $unidade): AprovacaoDeDesconto
    {
        $this->vendedorNasDuas();

        return $this->pedido((int) $this->pedirAprovacao($this->vendaNa($unidade))->assertCreated()->json('id'));
    }

    public function test_vendedor_de_duas_unidades_pede_e_vende_na_unidade_escolhida(): void
    {
        $pedido = $this->pedidoNa($this->filial);
        $this->assertSame($this->filial->id, $pedido->empresa_id);
        $this->assertSame($this->filial->id, $pedido->foto['empresa_id']);

        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertNotFound();
        $this->entrarComo($this->gerenteDaFilial);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');

        $this->vendedorNasDuas();
        $this->post(route('vendas.store'), $this->vendaNa($this->filial) + ['aprovacao_id' => $pedido->id])->assertSessionHas('sucesso');

        $this->assertSame($this->filial->id, (int) Pagamento::withoutGlobalScopes()->sole()->empresa_id);
        $this->assertSame(Situacao::Usado, $pedido->fresh()->situacao);
    }

    /** A aprovacao de uma unidade nao grava na outra, e a tentativa nao a derruba. */
    public function test_aprovacao_da_matriz_nao_grava_na_filial_e_continua_valendo(): void
    {
        $pedido = $this->pedidoNa($this->loja['empresa']);
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);

        $this->post(route('vendas.store'), $this->vendaNa($this->filial) + ['aprovacao_id' => $pedido->id])
            ->assertSessionHas('erro', 'Aprovação não encontrada para esta venda.');

        $this->assertSame(0, Pagamento::withoutGlobalScopes()->count());
        $this->assertSame(0, VendaProduto::withoutGlobalScopes()->count());
        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
    }

    /** Outra aba filtrou a matriz durante a espera: a venda continua sendo da filial, no pedido e ao salvar. */
    public function test_o_filtro_da_listagem_em_outra_unidade_nao_atrapalha_pedir_nem_salvar(): void
    {
        $this->vendedorNasDuas();
        session(['empresa_contexto_atual' => $this->loja['empresa']->id]);

        $pedido = $this->pedido((int) $this->pedirAprovacao($this->vendaNa($this->filial))->assertCreated()->json('id'));
        $this->assertSame($this->filial->id, $pedido->empresa_id);
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);

        $this->post(route('vendas.store'), $this->vendaNa($this->filial) + ['aprovacao_id' => $pedido->id])->assertSessionHas('sucesso');

        $this->assertSame($this->filial->id, (int) Pagamento::withoutGlobalScopes()->sole()->empresa_id);
        $this->assertSame($this->filial->id, (int) VendaProduto::withoutGlobalScopes()->sole()->empresa_id);
        $this->assertSame($this->filial->id, (int) MovimentoEstoque::withoutGlobalScopes()->firstOrFail()->empresa_id);
        $this->assertSame($this->loja['empresa']->id, session('empresa_contexto_atual'), 'O filtro da pessoa volta como estava.');
        $this->assertFalse(session()->has('empresa_criacao_atual'));
    }

    /** O carne e conferido pela forma da unidade da venda, mesmo com o filtro em outra. */
    public function test_crediario_da_filial_exige_os_dados_do_carne_com_o_filtro_na_matriz(): void
    {
        $crediario = FormaPagamento::withoutGlobalScopes()->where('empresa_id', $this->filial->id)->where('tipo', 'crediario')->firstOrFail();
        $this->vendedorNasDuas();
        session(['empresa_contexto_atual' => $this->loja['empresa']->id]);

        $this->pedirAprovacao(['recebimentos' => [['forma_pagamento_id' => $crediario->id, 'valor' => 210]]] + $this->vendaNa($this->filial))
            ->assertUnprocessable()->assertJsonValidationErrors(['numero_parcelas', 'primeiro_vencimento', 'forma_recebimento_prazo']);
    }

    /** O profissional tem de atender na unidade da venda, nao na do filtro. */
    public function test_profissional_e_conferido_na_unidade_da_venda(): void
    {
        $rede = $this->loja['rede'];
        $daMatriz = $this->criarUsuarioComum($rede, $this->loja['empresa'], 'Vendedor');
        $daFilial = $this->criarUsuarioComum($rede, $this->filial, 'Vendedor');
        Usuario::withoutGlobalScopes()->whereKey([$daMatriz->id, $daFilial->id])->update(['atende' => true]);
        $servico = fn (Usuario $quem): array => ['empresa_id' => $this->filial->id, 'atendente_id' => $quem->id, 'recebimentos' => [['valor' => 90] + $this->vendaNa($this->filial)['recebimentos'][0]]] + $this->vendaDeServicoUnico();
        $this->vendedorNasDuas();
        session(['empresa_contexto_atual' => $this->loja['empresa']->id]);

        $this->pedirAprovacao($servico($daMatriz))->assertUnprocessable()->assertJsonValidationErrors('atendente_id');
        $this->pedirAprovacao($servico($daFilial))->assertCreated();
    }

    public function test_nao_pede_em_unidade_que_nao_acessa(): void
    {
        $this->vendedor->empresas()->detach($this->filial->id);
        $this->entrarComo($this->vendedor);

        $this->pedirAprovacao($this->vendaNa($this->filial))->assertUnprocessable()->assertJsonValidationErrors('empresa_id');

        $this->assertSame(0, AprovacaoDeDesconto::withoutGlobalScopes()->count());
    }

    public function test_nao_pede_com_produto_ou_cliente_de_outra_rede(): void
    {
        $outra = $this->criarRede('outra');
        $produto = ProdutoFactory::new()->create(['rede_id' => $outra['rede']->id, 'valor_venda' => 230]);
        $cliente = ClienteFactory::new()->create(['rede_id' => $outra['rede']->id]);
        $this->entrarComo($this->vendedor);

        $this->pedirAprovacao($this->vendaDeProduto(['itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 210]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('itens.0.produto_id');
        $this->pedirAprovacao($this->vendaDeProduto(['cliente_id' => $cliente->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('cliente_id');

        $this->assertSame(0, AprovacaoDeDesconto::withoutGlobalScopes()->count());
    }
}
