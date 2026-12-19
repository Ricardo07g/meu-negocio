<?php

declare(strict_types=1);

namespace Tests\Feature\Pagamento;

use App\Modules\Pagamento\Models\Pagamento;
use Database\Factories\PagamentoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

class FiltroMesReferenciaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @return array{0: array, 1: Pagamento, 2: Pagamento} */
    private function cenario(): array
    {
        $contexto = $this->criarRedeAutenticada();
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];

        $novembro = PagamentoFactory::new()->aPrazo()->create($base + ['mes_referencia' => '2026-11-01']);
        $dezembro = PagamentoFactory::new()->aPrazo()->create($base + ['mes_referencia' => '2026-12-01']);

        return [$contexto, $novembro, $dezembro];
    }

    public function test_filtro_de_mes_mostra_so_os_titulos_daquele_mes(): void
    {
        [, $novembro, $dezembro] = $this->cenario();

        $resp = $this->get(route('pagamentos.index', ['mes_referencia' => '2026-11']));

        $resp->assertOk();
        $ids = $resp->viewData('pagamentos')->pluck('id');
        $this->assertTrue($ids->contains($novembro->id));
        $this->assertFalse($ids->contains($dezembro->id));
    }

    public function test_mes_de_referencia_invalido_e_ignorado(): void
    {
        [, $novembro, $dezembro] = $this->cenario();

        foreach (['abc', '2026-13', '2026-00', '2026-11-01'] as $invalido) {
            $resp = $this->get(route('pagamentos.index', ['mes_referencia' => $invalido]));

            $resp->assertOk();
            $ids = $resp->viewData('pagamentos')->pluck('id');
            $this->assertTrue($ids->contains($novembro->id), "valor: {$invalido}");
            $this->assertTrue($ids->contains($dezembro->id), "valor: {$invalido}");
        }
    }
}
