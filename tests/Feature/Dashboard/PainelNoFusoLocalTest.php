<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Enums\StatusCaixa;
use App\Modules\Caixa\Models\Caixa;
use App\Modules\Conta\Models\Conta;
use App\Modules\Dashboard\Services\DashboardService;
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{AgendamentoFactory, BaixaPagamentoFactory, PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O painel fala do dia e do mes de quem trabalha, em Brasilia. Na ultima noite do ano,
 * as 22h30 de Brasilia ja e 01h30 de 1o de janeiro em UTC: sem o fuso local, o painel
 * contava os agendamentos de amanha, sumia com o caixa aberto e jogava a venda da noite
 * no mes seguinte.
 */
class PainelNoFusoLocalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        // 31/12/2026 22h30 em Sao Paulo.
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function base(array $contexto): array
    {
        return ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];
    }

    public function test_agendamentos_de_hoje_e_proximos_sao_do_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        // O horario do agendamento e gravado como digitado (relogio de parede).
        AgendamentoFactory::new()->create($this->base($contexto) + ['inicio' => '2026-12-31 23:00:00', 'fim' => '2026-12-31 23:30:00']);
        AgendamentoFactory::new()->create($this->base($contexto) + ['inicio' => '2027-01-01 10:00:00', 'fim' => '2027-01-01 11:00:00']);

        $painel = app(DashboardService::class);

        $this->assertSame(1, $painel->agendamentosHoje(), 'Conta o das 23h de hoje, não o de amanhã.');
        $this->assertSame(1, $painel->agendamentosAindaPorVir(), 'As 22h30 locais, o das 23h ainda esta por vir.');
        $agenda = $painel->agendaDeHoje();
        $this->assertSame(1, $agenda['total']);
        $this->assertSame('23:00', $agenda['itens']->first()->inicio->format('H:i'));
    }

    public function test_caixa_aberto_hoje_e_o_do_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        Caixa::create($this->base($contexto) + [
            'usuario_id' => $contexto['usuario']->id,
            'conta_id' => Conta::where('empresa_id', $contexto['empresa']->id)->where('eh_caixa_padrao', true)->value('id'),
            'data' => '2026-12-31',
            'saldo_abertura' => 0,
            'status' => StatusCaixa::Aberto,
        ]);

        $this->assertCount(1, app(DashboardService::class)->caixasAbertosHoje());
    }

    public function test_venda_da_noite_de_31_conta_na_receita_de_dezembro(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $pagamento = PagamentoFactory::new()->create($this->base($contexto));
        $parcela = ParcelaPagamentoFactory::new()->create($this->base($contexto) + ['pagamento_id' => $pagamento->id]);
        BaixaPagamentoFactory::new()->create($this->base($contexto) + [
            'parcela_pagamento_id' => $parcela->id,
            'valor' => 120.00, 'multa' => 0, 'juros' => 0, 'desconto' => 0,
            'data' => now(), // 01h30 UTC de 1o/01 = 22h30 de 31/12 em Brasilia
        ]);

        $painel = app(DashboardService::class);

        $this->assertSame(120.00, $painel->receitaMes(), 'Ainda é dezembro em Brasília.');
        $this->assertSame(0.0, $painel->receitaMesAnterior());
        $fluxo = $painel->fluxoUltimos6Meses();
        $this->assertSame('Dez/26', end($fluxo)['label']);
        $this->assertSame(120.00, end($fluxo)['receita']);
    }

    public function test_parcela_que_vence_hoje_entra_nos_vencimentos_proximos(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $pagamento = PagamentoFactory::new()->create($this->base($contexto));
        ParcelaPagamentoFactory::new()->pendente()->create($this->base($contexto) + [
            'pagamento_id' => $pagamento->id,
            'data_vencimento' => '2026-12-31',
        ]);

        $this->assertCount(1, app(DashboardService::class)->parcelasVencendo());
    }
}
