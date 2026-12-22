<?php

declare(strict_types=1);

namespace Tests\Feature\Cliente;

use App\Modules\Cliente\Models\Cliente;
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * "Vencido" na lista de clientes e o dia do calendario de quem usa: as 22h de Brasilia o
 * `today()` do app (UTC) ja e amanha, e o cliente cuja parcela vence hoje virava devedor.
 */
class SituacaoFinanceiraNoFusoLocalTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 01:00:00', 'UTC')); // 22/12 22h local
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clienteComParcela(array $contexto, string $nome, string $vencimento): Cliente
    {
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];
        $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id, 'nome' => $nome]);
        $pagamento = PagamentoFactory::new()->aPrazo()->create($base + ['cliente_id' => $cliente->id]);
        ParcelaPagamentoFactory::new()->pendente()->create($base + ['pagamento_id' => $pagamento->id, 'data_vencimento' => $vencimento]);

        return $cliente;
    }

    public function test_cliente_cuja_parcela_vence_hoje_nao_aparece_como_vencido_as_22h(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->clienteComParcela($contexto, 'Cliente Vence Hoje', '2026-12-22');
        $this->clienteComParcela($contexto, 'Cliente Venceu Ontem', '2026-12-21');

        $this->get(route('clientes.index', ['situacao_financeira' => 'vencido']))->assertOk()
            ->assertSee('Cliente Venceu Ontem')
            ->assertDontSee('Cliente Vence Hoje');

        $this->get(route('clientes.index', ['situacao_financeira' => 'pendente']))->assertOk()
            ->assertSee('Cliente Vence Hoje')
            ->assertDontSee('Cliente Venceu Ontem');
    }
}
