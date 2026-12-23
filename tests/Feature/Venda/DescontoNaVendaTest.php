<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{CondicaoPagamento, StatusPagamento, TipoFormaPagamento};
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Produto\Models\Produto;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\RecebimentoData;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto, VendaProdutoItem};
use App\Modules\Venda\Services\VendaService;
use Carbon\Carbon;
use Database\Factories\{AgendamentoFactory, ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O desconto e calculado no servidor pela tabela do cadastro (spec 2026-12-22, secao 7) e a
 * venda acima do limite de quem vende e recusada (etapa 1: ainda sem pedido de aprovacao).
 * Nenhum preco, desconto ou acrescimo do formulario e levado em conta: so o valor cobrado.
 */
class DescontoNaVendaTest extends TestCase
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

    private function vendedorComLimite(float $limite): Usuario
    {
        $perfil = $this->garantirRole('Vendedor', $this->ctx['rede']);
        $perfil->syncPermissions(['agendamento.ver', 'agendamento.criar', 'agendamento.editar', 'agendamento.cancelar']);
        $perfil->forceFill(['limite_desconto' => $limite])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $vendedor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Vendedor');
        $this->actingAs($vendedor);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);

        return $vendedor;
    }

    private function pix(): int
    {
        return FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Pix->value)->firstOrFail()->id;
    }

    private function produto(float $preco, int $estoque = 10): Produto
    {
        return ProdutoFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'valor_venda' => $preco, 'quantidade' => $estoque]);
    }

    /** @param list<array<string, mixed>> $itens */
    private function venderProdutos(array $itens, float $recebido): TestResponse
    {
        return $this->post(route('vendas.store'), [
            'tipo_venda' => 'produto',
            'itens' => $itens,
            'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => $recebido]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function venderServico(int $servicoId, float $recebido, array $extra = []): TestResponse
    {
        return $this->post(route('vendas.store'), $extra + [
            'tipo_venda' => 'servico',
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id,
            'servico_id' => $servicoId,
            'atendente_id' => $this->ctx['usuario']->id,
            'data' => now()->addDay()->format('Y-m-d'),
            'horario' => '10:00',
            'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => $recebido]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ]);
    }

    private function assertVendeu(TestResponse $resposta): void
    {
        $resposta->assertRedirect(route('vendas.index'));
        $resposta->assertSessionHas('sucesso');
        $resposta->assertSessionMissing('erro');
    }

    // ── Produto ───────────────────────────────────────────────────────────

    public function test_produto_abaixo_da_tabela_grava_desconto(): void
    {
        $vendedor = $this->vendedorComLimite(10);
        $produto = $this->produto(100.00);

        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 2, 'valor_cobrado' => 95.00],
        ], 190.00));

        $venda = VendaProduto::firstOrFail();
        $this->assertEquals(200.00, (float) $venda->subtotal);
        $this->assertEquals(10.00, (float) $venda->desconto);
        $this->assertEquals(0.00, (float) $venda->acrescimo);
        $this->assertEquals(190.00, (float) $venda->valor_total);

        $item = VendaProdutoItem::firstOrFail();
        $this->assertEquals(100.00, (float) $item->valor_unitario, 'O item guarda o preco do cadastro na hora.');
        $this->assertEquals(10.00, (float) $item->desconto);
        $this->assertEquals(190.00, (float) $item->subtotal);

        $pagamento = Pagamento::firstOrFail();
        $this->assertEquals(190.00, (float) $pagamento->valor_total);
        $this->assertEquals(200.00, (float) $pagamento->valor_tabela);
        $this->assertSame($vendedor->id, $pagamento->vendedor_id);
        $this->assertSame(5.0, $pagamento->percentualDeDesconto());
    }

    public function test_preco_unitario_do_request_e_ignorado(): void
    {
        $this->vendedorComLimite(0);
        $produto = $this->produto(100.00);

        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_unitario' => 1.00, 'valor_cobrado' => 100.00],
        ], 100.00));

        $this->assertEquals(100.00, (float) VendaProdutoItem::firstOrFail()->valor_unitario);
        $this->assertEquals(100.00, (float) Pagamento::firstOrFail()->valor_tabela);
    }

    public function test_desconto_e_acrescimo_antigos_do_request_sao_ignorados(): void
    {
        $this->vendedorComLimite(0);
        $produto = $this->produto(100.00);

        // O formulario antigo descontava pelo campo `desconto`: a soma dos recebimentos e
        // conferida contra o cobrado calculado, e o campo e ignorado.
        $this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 100.00, 'desconto' => 50.00, 'acrescimo' => 0],
        ], 50.00)->assertSessionHasErrors('recebimentos');

        $this->assertSame(0, VendaProduto::count());
    }

    public function test_item_sem_valor_cobrado_e_recusado(): void
    {
        $this->vendedorComLimite(10);
        $produto = $this->produto(100.00);

        $this->venderProdutos([['produto_id' => $produto->id, 'quantidade' => 1]], 100.00)
            ->assertSessionHasErrors('itens.0.valor_cobrado');
    }

    public function test_acima_do_limite_e_recusado_e_nada_e_gravado(): void
    {
        $this->vendedorComLimite(5);
        $produto = $this->produto(100.00, estoque: 10);

        $this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 90.00],
        ], 90.00)->assertSessionHas('erro', 'O desconto desta venda é de R$ 10,00 (10%) e passa do seu limite de 5% (até R$ 5,00). Ajuste os valores ou peça a um administrador para registrar a venda.');

        $this->assertSame(0, VendaProduto::count());
        $this->assertSame(0, Pagamento::count());
        $this->assertSame(0, MovimentoEstoque::count());
        $this->assertSame(10, $produto->fresh()->quantidade);
    }

    public function test_dentro_do_limite_passa(): void
    {
        $this->vendedorComLimite(5);
        $produto = $this->produto(100.00);

        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 95.00],
        ], 95.00));
    }

    public function test_perfil_com_zero_recusa_qualquer_desconto(): void
    {
        $this->vendedorComLimite(0);
        $produto = $this->produto(100.00);

        $this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 99.99],
        ], 99.99)->assertSessionHas('erro', 'Seu perfil não permite dar desconto. Ajuste os valores ou peça a um administrador para registrar a venda.');

        $this->assertSame(0, VendaProduto::count());
    }

    public function test_admin_vende_com_qualquer_desconto(): void
    {
        $produto = $this->produto(100.00);

        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 10.00],
        ], 10.00));

        $pagamento = Pagamento::firstOrFail();
        $this->assertEquals(10.00, (float) $pagamento->valor_total);
        $this->assertEquals(100.00, (float) $pagamento->valor_tabela);
        $this->assertSame($this->ctx['usuario']->id, $pagamento->vendedor_id);
    }

    public function test_acrescimo_nunca_e_barrado(): void
    {
        $this->vendedorComLimite(0);
        $produto = $this->produto(100.00);

        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 120.00],
        ], 120.00));

        $venda = VendaProduto::firstOrFail();
        $this->assertEquals(20.00, (float) $venda->acrescimo);
        $this->assertEquals(120.00, (float) $venda->valor_total);
        $this->assertSame(0.0, Pagamento::firstOrFail()->percentualDeDesconto());
    }

    public function test_desconto_e_pelo_total_da_venda(): void
    {
        $this->vendedorComLimite(0);
        $a = $this->produto(100.00);
        $b = $this->produto(50.00);

        // 10 a menos num item e 10 a mais no outro: o total bate com a tabela, sem desconto.
        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $a->id, 'quantidade' => 1, 'valor_cobrado' => 90.00],
            ['produto_id' => $b->id, 'quantidade' => 1, 'valor_cobrado' => 60.00],
        ], 150.00));

        $venda = VendaProduto::firstOrFail();
        $this->assertEquals(10.00, (float) $venda->desconto);
        $this->assertEquals(10.00, (float) $venda->acrescimo);
        $this->assertEquals(150.00, (float) $venda->valor_total);
    }

    public function test_soma_dos_recebimentos_confere_com_o_cobrado(): void
    {
        $this->vendedorComLimite(10);
        $produto = $this->produto(100.00);

        $this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => 95.00],
        ], 100.00)->assertSessionHasErrors('recebimentos');
    }

    public function test_produto_de_outra_rede_e_recusado(): void
    {
        $outra = $this->criarRede('outra');
        $alheio = ProdutoFactory::new()->create(['rede_id' => $outra['rede']->id, 'valor_venda' => 100.00, 'quantidade' => 5]);

        $this->venderProdutos([
            ['produto_id' => $alheio->id, 'quantidade' => 1, 'valor_cobrado' => 100.00],
        ], 100.00)->assertSessionHasErrors('itens.0.produto_id');

        $this->assertSame(0, VendaProduto::withoutGlobalScopes()->count());
        $this->assertSame(5, $alheio->fresh()->quantidade);
    }

    public function test_cancelar_venda_com_desconto_estorna_o_cobrado(): void
    {
        $produto = $this->produto(100.00, estoque: 10);
        $this->assertVendeu($this->venderProdutos([
            ['produto_id' => $produto->id, 'quantidade' => 2, 'valor_cobrado' => 80.00],
        ], 160.00));
        $venda = VendaProduto::firstOrFail();

        $this->patch(route('vendas.cancelar-produto', $venda))->assertSessionHas('sucesso');

        $pagamento = Pagamento::firstOrFail();
        $this->assertSame(StatusPagamento::Estornado, $pagamento->status);
        $this->assertEquals(160.00, (float) $pagamento->parcelas->first()->baixas->sum('valor'));
        $this->assertNotNull($pagamento->parcelas->first()->baixas->first()->estornado_em);
        $this->assertSame(10, $produto->fresh()->quantidade);
    }

    public function test_chamada_interna_sem_valor_cobrado_vende_pela_tabela(): void
    {
        $this->vendedorComLimite(0);
        $produto = $this->produto(100.00);

        // Sem cobrado, nunca desconto por omissao: vale o preco do cadastro.
        app(VendaService::class)->criarVendaProduto(
            cliente_id: null,
            itens: [['produto_id' => $produto->id, 'quantidade' => 1]],
            condicao: CondicaoPagamento::AVista,
            mesReferencia: Carbon::now()->startOfMonth(),
            recebimentos: [new RecebimentoData(forma: FormaPagamento::findOrFail($this->pix()), valor: 100.00)],
        );

        $this->assertEquals(100.00, (float) VendaProduto::firstOrFail()->valor_total);
    }

    // ── Servico ───────────────────────────────────────────────────────────

    public function test_servico_unico_com_valor_cobrado(): void
    {
        $vendedor = $this->vendedorComLimite(10);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);

        $this->assertVendeu($this->venderServico($servico->id, 180.00, ['valor_cobrado' => 180.00]));

        $pagamento = Pagamento::firstOrFail();
        $this->assertEquals(180.00, (float) $pagamento->valor_total);
        $this->assertEquals(200.00, (float) $pagamento->valor_tabela);
        $this->assertSame($vendedor->id, $pagamento->vendedor_id);
    }

    public function test_servico_unico_sem_valor_cobrado_vale_a_tabela(): void
    {
        $this->vendedorComLimite(0);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);

        $this->assertVendeu($this->venderServico($servico->id, 200.00));

        $pagamento = Pagamento::firstOrFail();
        $this->assertEquals(200.00, (float) $pagamento->valor_total);
        $this->assertEquals(200.00, (float) $pagamento->valor_tabela);
    }

    public function test_servico_unico_acima_do_limite_nao_cria_agendamento(): void
    {
        $this->vendedorComLimite(5);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);

        $this->venderServico($servico->id, 150.00, ['valor_cobrado' => 150.00])
            ->assertSessionHas('erro');

        $this->assertSame(0, Agendamento::count());
        $this->assertSame(0, Pagamento::count());
    }

    public function test_etapas_proporcional_grava_desconto(): void
    {
        $this->vendedorComLimite(5);
        // Cadastro: 2 sessoes por R$ 200. Vendendo 4, a tabela e R$ 400.
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);

        $this->assertVendeu($this->venderServico($servico->id, 380.00, [
            'valor_total' => 380.00,
            'datas' => [now()->addDays(1)->format('Y-m-d'), now()->addDays(8)->format('Y-m-d'), now()->addDays(15)->format('Y-m-d'), now()->addDays(22)->format('Y-m-d')],
        ]));

        $etapas = VendaEtapas::firstOrFail();
        $this->assertEquals(380.00, (float) $etapas->valor_total);
        $this->assertEquals(20.00, (float) $etapas->desconto);
        $this->assertEquals(400.00, (float) Pagamento::firstOrFail()->valor_tabela);
    }

    /** Com 3 casas a venda gravaria 100,01 e o titulo 100,00: os dois tem de ser o mesmo valor. */
    public function test_etapas_com_mais_de_dois_decimais_e_recusado(): void
    {
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 100.00]);

        $this->venderServico($servico->id, 100.01, [
            'valor_total' => '100.005',
            'datas' => [now()->addDays(1)->format('Y-m-d'), now()->addDays(8)->format('Y-m-d')],
        ])->assertSessionHasErrors('valor_total');

        $this->assertSame(0, VendaEtapas::count());
    }

    public function test_etapas_acima_do_limite_e_recusado(): void
    {
        $this->vendedorComLimite(5);
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);

        $this->venderServico($servico->id, 150.00, [
            'valor_total' => 150.00,
            'datas' => [now()->addDays(1)->format('Y-m-d'), now()->addDays(8)->format('Y-m-d')],
        ])->assertSessionHas('erro');

        $this->assertSame(0, VendaEtapas::count());
        $this->assertSame(0, Agendamento::count());
    }

    public function test_cobranca_de_atendimento_ignora_valor_cobrado(): void
    {
        $this->vendedorComLimite(0);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 150.00]);
        $agendamento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $this->ctx['rede']->id,
            'empresa_id' => $this->ctx['empresa']->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->ctx['usuario']->id,
        ]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'agendamento_id' => $agendamento->id,
            'valor_cobrado' => 1.00,
            'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => 150.00]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        $pagamento = Pagamento::where('agendamento_id', $agendamento->id)->firstOrFail();
        $this->assertEquals(150.00, (float) $pagamento->valor_total);
        $this->assertEquals(150.00, (float) $pagamento->valor_tabela);
    }
}
