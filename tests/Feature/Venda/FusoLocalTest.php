<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{StatusParcela, StatusVendaEtapas, StatusVendaProduto, TipoFormaPagamento};
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{BaixaPagamentoFactory, CaixaFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Venda no relogio de quem vende (Sao Paulo), com o app em UTC.
 *
 * Padrao: 22h de 22/12 em Sao Paulo = 01h de 23/12 em UTC. O `today()` do app ja e
 * amanha; o caixa, o vencimento a vista, o filtro "hoje" e o recibo nao podem ser.
 */
class FusoLocalTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 01:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vendaProdutoCriadaEm(array $contexto, string $instanteUtc): VendaProduto
    {
        $venda = VendaProduto::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'data' => CarbonImmutable::parse($instanteUtc, 'UTC')->setTimezone('America/Sao_Paulo')->toDateString(),
            'subtotal' => 50.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'valor_total' => 50.00,
            'status' => StatusVendaProduto::Ativa,
        ]);
        DB::table('vendas_produto')->where('id', $venda->id)->update(['created_at' => $instanteUtc]);

        return $venda;
    }

    /** @return list<int> ids das vendas de produto listadas */
    private function idsListados(array $filtros): array
    {
        $vendas = $this->get(route('vendas.index', $filtros))->assertOk()->viewData('vendas');

        return collect($vendas->items())->where('tipo', 'produto')->pluck('id')->sort()->values()->all();
    }

    private function htmlDoRecibo(string $url): string
    {
        $html = '';
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('stream')->andReturn(response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']));
        Pdf::shouldReceive('loadView')->once()->andReturnUsing(function (string $view, array $dados) use (&$html, $pdf) {
            $html = view($view, $dados)->render();

            return $pdf;
        });

        $this->get($url)->assertOk();

        return $html;
    }

    public function test_filtro_hoje_pega_as_vendas_do_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $ontemAs23h = $this->vendaProdutoCriadaEm($contexto, '2026-12-22 02:00:00'); // 21/12 23h local
        $hojeAs20h30 = $this->vendaProdutoCriadaEm($contexto, '2026-12-22 23:30:00'); // 22/12 20h30 local
        $hojeAs21h30 = $this->vendaProdutoCriadaEm($contexto, '2026-12-23 00:30:00'); // 22/12 21h30 local

        $this->assertSame([$hojeAs20h30->id, $hojeAs21h30->id], $this->idsListados(['periodo_preset' => 'hoje']));
        $this->assertSame([$ontemAs23h->id], $this->idsListados(['periodo_preset' => 'ontem']));
        $this->assertSame(
            [$hojeAs20h30->id, $hojeAs21h30->id],
            $this->idsListados(['data_inicio' => '2026-12-22', 'data_fim' => '2026-12-22']),
            'Data digitada no filtro tambem e dia local.',
        );
    }

    public function test_data_invalida_no_filtro_e_ignorada_sem_quebrar_a_tela(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $venda = $this->vendaProdutoCriadaEm($contexto, '2026-12-22 23:30:00');

        $this->assertSame([$venda->id], $this->idsListados(['data_inicio' => '22/12/2026']));
    }

    public function test_venda_a_vista_em_dinheiro_as_22h_usa_o_caixa_e_o_dia_locais(): void
    {
        $contexto = $this->criarRedeAutenticada();
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'data' => '2026-12-22',
        ]);
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'quantidade' => 5, 'valor_venda' => 40.00]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'produto',
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_unitario' => 40.00, 'desconto' => 0, 'acrescimo' => 0]],
            'recebimentos' => [
                ['forma_pagamento_id' => $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Dinheiro)->id, 'valor' => 40.00],
            ],
            'mes_referencia' => '2026-12-01',
        ])->assertRedirect(route('vendas.index'))->assertSessionHas('sucesso')->assertSessionMissing('erro');

        $venda = VendaProduto::firstOrFail();
        $this->assertSame('2026-12-22', $venda->data->toDateString(), 'A venda e do dia local.');

        $parcela = Pagamento::with('parcelas')->firstOrFail()->parcelas->first();
        $this->assertSame('2026-12-22', $parcela->data_vencimento->toDateString(), 'A vista vence hoje, no dia local.');
        $this->assertSame(StatusParcela::Pago, $parcela->status);
    }

    public function test_crediario_aceita_primeiro_vencimento_hoje_as_22h(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'quantidade' => 5, 'valor_venda' => 90.00]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'produto',
            'cliente_id' => $cliente->id,
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_unitario' => 90.00, 'desconto' => 0, 'acrescimo' => 0]],
            'recebimentos' => [
                ['forma_pagamento_id' => $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Crediario)->id, 'valor' => 90.00],
            ],
            'forma_recebimento_prazo' => 'carne',
            'numero_parcelas' => 3,
            'primeiro_vencimento' => '2026-12-22',
            'mes_referencia' => '2026-12-01',
        ])->assertSessionHasNoErrors()->assertSessionHas('sucesso');

        $vencimentos = Pagamento::with('parcelas')->firstOrFail()->parcelas
            ->sortBy('numero')->map(fn ($p) => $p->data_vencimento->toDateString())->values()->all();
        $this->assertSame(['2026-12-22', '2027-01-22', '2027-02-22'], $vencimentos);
    }

    public function test_crediario_recusa_primeiro_vencimento_de_ontem(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'quantidade' => 5, 'valor_venda' => 90.00]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'produto',
            'cliente_id' => $cliente->id,
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_unitario' => 90.00, 'desconto' => 0, 'acrescimo' => 0]],
            'recebimentos' => [
                ['forma_pagamento_id' => $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Crediario)->id, 'valor' => 90.00],
            ],
            'forma_recebimento_prazo' => 'carne',
            'numero_parcelas' => 3,
            'primeiro_vencimento' => '2026-12-21',
            'mes_referencia' => '2026-12-01',
        ])->assertSessionHasErrors(['primeiro_vencimento' => 'O primeiro vencimento não pode ser antes de hoje.']);

        $this->assertSame(0, Pagamento::count());
    }

    public function test_tela_de_venda_sugere_datas_locais_na_virada_do_ano(): void
    {
        // 31/12 as 22h em Sao Paulo: em UTC ja e 01/01.
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:00:00', 'UTC'));
        $this->criarRedeAutenticada();

        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('value="2026-12-31"', false)        // data da venda
            ->assertSee('max="2026-12-31"', false)
            ->assertSee('min="2026-12-31"', false)          // primeiro vencimento
            ->assertSee('value="2026-12"', false)           // competencia
            ->assertSee('"2027-01-30"', false)              // hoje local + 30
            ->assertDontSee('2027-01-31');
    }

    public function test_data_da_venda_de_servico_e_o_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $etapas = VendaEtapas::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id])->id,
            'servico_id' => ServicoFactory::new()->etapas(3)->create(['rede_id' => $contexto['rede']->id])->id,
            'atendente_id' => $contexto['usuario']->id,
            'data' => '2026-12-28',
            'valor_total' => 300.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'qtd_etapas' => 3,
            'status' => StatusVendaEtapas::Ativo,
        ]); // created_at = 23/12 01:00 UTC = 22/12 22h local

        $this->get(route('vendas.show', ['etapas', $etapas->id]))
            ->assertOk()
            ->assertSee('22/12/2026')
            ->assertDontSee('23/12/2026');
    }

    public function test_recibo_mostra_emissao_e_baixa_no_fuso_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];
        $venda = $this->vendaProdutoCriadaEm($contexto, '2026-12-23 01:00:00');

        $pagamento = PagamentoFactory::new()->create($base + ['venda_produto_id' => $venda->id, 'valor_total' => 50.00]);
        $parcela = ParcelaPagamentoFactory::new()->create($base + [
            'pagamento_id' => $pagamento->id,
            'valor' => 50.00,
            'data_vencimento' => '2026-12-22',
        ]);
        BaixaPagamentoFactory::new()->create($base + ['parcela_pagamento_id' => $parcela->id, 'valor' => 50.00, 'data' => now()]);

        $html = $this->htmlDoRecibo(route('vendas.recibo', ['produto', $venda->id]));

        $this->assertStringContainsString('22/12/2026 22:00', $html);
        $this->assertStringNotContainsString('23/12/2026', $html);
    }
}
