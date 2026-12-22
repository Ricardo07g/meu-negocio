<?php

declare(strict_types=1);

namespace Tests\Feature\Conta;

use App\Enums\{FormatoExportacao, StatusExportacao, TipoConta};
use App\Modules\Caixa\Models\BaixaPagamento;
use App\Modules\Conta\Jobs\GerarExportacaoExtrato;
use App\Modules\Conta\Models\{Conta, Exportacao};
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{BaixaPagamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Extrato da conta banco/carteira (recebimentos) no mes de quem usa.
 *
 * `baixas_pagamento.data` e instante em UTC. O recebimento das 22h de 31/12 em Sao Paulo
 * (01h de 01/01 em UTC) e de DEZEMBRO: tem de aparecer no extrato e na planilha de
 * dezembro, com a hora local, e nao no mes seguinte.
 */
class ExtratoNoFusoLocalTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:00:00', 'UTC')); // 31/12 22h local
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contaBanco(array $contexto): Conta
    {
        return Conta::where('empresa_id', $contexto['empresa']->id)->where('tipo', TipoConta::Banco)->firstOrFail();
    }

    private function recebimentoAgora(array $contexto, Conta $conta, string $cliente): BaixaPagamento
    {
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];
        $clienteModel = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id, 'nome' => $cliente]);
        $pagamento = PagamentoFactory::new()->create($base + ['cliente_id' => $clienteModel->id]);
        $parcela = ParcelaPagamentoFactory::new()->create($base + ['pagamento_id' => $pagamento->id]);

        return BaixaPagamentoFactory::new()->create($base + [
            'parcela_pagamento_id' => $parcela->id,
            'conta_id' => $conta->id,
            'valor' => 75.00,
            'data' => now(),
        ]);
    }

    public function test_recebimento_das_22h_de_31_12_fica_no_extrato_de_dezembro_com_a_hora_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $conta = $this->contaBanco($contexto);
        $this->recebimentoAgora($contexto, $conta, 'Cliente Reveillon');

        $this->get(route('contas.extrato', ['conta' => $conta, 'mes' => '2026-12']))
            ->assertOk()
            ->assertSee('Cliente Reveillon')
            ->assertSee('31/12/2026 22:00')
            ->assertViewHas('recebidoLiquido', 75.00);

        $this->get(route('contas.extrato', ['conta' => $conta, 'mes' => '2027-01']))
            ->assertOk()
            ->assertDontSee('Cliente Reveillon')
            ->assertViewHas('recebidoLiquido', 0.0);
    }

    public function test_sem_mes_na_url_o_extrato_abre_no_mes_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $conta = $this->contaBanco($contexto);

        $resposta = $this->get(route('contas.extrato', ['conta' => $conta]))->assertOk();

        $this->assertSame('2026-12', $resposta->viewData('mesSelecionado')->format('Y-m'));
        $this->assertTrue($resposta->viewData('ehMesAtual'));
    }

    public function test_planilha_de_dezembro_traz_o_recebimento_das_22h_do_ultimo_dia(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRedeAutenticada();
        $conta = $this->contaBanco($contexto);
        $this->recebimentoAgora($contexto, $conta, 'Cliente Reveillon');

        $exportacao = Exportacao::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'conta_id' => $conta->id,
            'usuario_id' => $contexto['usuario']->id,
            'formato' => FormatoExportacao::Csv,
            'periodo_inicio' => '2026-12-01',
            'periodo_fim' => '2026-12-31',
            'status' => StatusExportacao::Processando,
        ]);

        (new GerarExportacaoExtrato($exportacao->id))->handle();

        $conteudo = (string) Storage::disk('r2')->get((string) $exportacao->refresh()->caminho);
        $this->assertStringContainsString('Cliente Reveillon', $conteudo);
        $this->assertStringContainsString('31/12/2026 22:00', $conteudo);
    }
}
