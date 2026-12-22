<?php

declare(strict_types=1);

namespace Tests\Feature\Pagamento;

use App\Modules\Pagamento\Models\{Pagamento, ParcelaPagamento};
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{BaixaPagamentoFactory, PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Contas a receber no relogio de quem usa (Sao Paulo), com o app em UTC.
 *
 * Todos os testes rodam as 22h de 22/12 em Sao Paulo — 01h de 23/12 em UTC: o `today()`
 * do app ja e amanha, o dia do negocio ainda nao.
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

    /** @return array{0: Pagamento, 1: ParcelaPagamento} */
    private function tituloComParcela(array $contexto, string $vencimento): array
    {
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];

        $pagamento = PagamentoFactory::new()->aPrazo()->create($base + ['valor_total' => 300.00]);
        $parcela = ParcelaPagamentoFactory::new()->pendente()->create($base + [
            'pagamento_id' => $pagamento->id,
            'valor' => 300.00,
            'data_vencimento' => $vencimento,
        ]);

        return [$pagamento, $parcela];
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

    public function test_parcela_que_vence_hoje_nao_esta_vencida_as_22h(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [, $hoje] = $this->tituloComParcela($contexto, '2026-12-22');
        [, $ontem] = $this->tituloComParcela($contexto, '2026-12-21');

        $this->assertFalse($hoje->fresh()->estaVencida(), 'Vence hoje: ainda em dia ate a meia-noite local.');
        $this->assertSame(0, $hoje->fresh()->diasAtraso());

        $this->assertTrue($ontem->fresh()->estaVencida());
        $this->assertSame(1, $ontem->fresh()->diasAtraso(), 'Um dia de atraso no calendario local, nao dois.');
    }

    public function test_tela_de_receber_parcela_nao_acusa_atraso_no_dia_do_vencimento(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [, $parcela] = $this->tituloComParcela($contexto, '2026-12-22');

        $this->get(route('parcelas-pagamento.baixa-form', $parcela))
            ->assertOk()
            ->assertDontSee('Parcela em atraso');
    }

    public function test_card_nao_destaca_saldo_vencido_de_parcela_que_vence_hoje(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->tituloComParcela($contexto, '2026-12-22');

        $this->get(route('pagamentos.index'))
            ->assertOk()
            ->assertDontSee('A receber:');
    }

    public function test_filtro_de_situacao_usa_o_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [$venceHoje] = $this->tituloComParcela($contexto, '2026-12-22');
        [$venceuOntem] = $this->tituloComParcela($contexto, '2026-12-21');

        $ids = fn (string $situacao): array => $this->get(route('pagamentos.index', ['situacao' => $situacao]))
            ->assertOk()
            ->viewData('pagamentos')->pluck('id')->all();

        $this->assertSame([$venceuOntem->id], $ids('vencido'));
        $this->assertSame([$venceHoje->id], $ids('em_dia'));
    }

    public function test_horario_da_baixa_aparece_no_fuso_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [, $parcela] = $this->tituloComParcela($contexto, '2027-01-22');

        BaixaPagamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'parcela_pagamento_id' => $parcela->id,
            'valor' => 100.00,
            'data' => now(), // instante em UTC: 23/12 01:00
        ]);

        $this->get(route('parcelas-pagamento.baixa-form', $parcela))
            ->assertOk()
            ->assertSee('22/12/2026 22:00')
            ->assertDontSee('23/12/2026 01:00');
    }

    public function test_recibo_mostra_datas_e_horas_no_fuso_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [$pagamento, $parcela] = $this->tituloComParcela($contexto, '2027-01-22');

        BaixaPagamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'parcela_pagamento_id' => $parcela->id,
            'valor' => 100.00,
            'data' => now(),
        ]);

        $html = $this->htmlDoRecibo(route('pagamentos.recibo', ['pagamento' => $pagamento->id]));

        // Emissao, lancamento (created_at) e baixa: todos as 22h de 22/12, nenhum as 01h de 23/12.
        $this->assertStringContainsString('22/12/2026 22:00', $html);
        $this->assertStringNotContainsString('23/12/2026', $html);
    }

    public function test_cancelar_parcela_anota_a_hora_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [, $parcela] = $this->tituloComParcela($contexto, '2027-01-22');

        $this->patch(route('parcelas-pagamento.cancelar', $parcela), ['motivo' => 'Desistiu'])
            ->assertSessionHas('sucesso');

        $this->assertStringContainsString('[Cancelada em 22/12/2026 22:00]', (string) $parcela->fresh()->observacao);
    }
}
