<?php

declare(strict_types=1);

namespace Tests\Feature\Despesa;

use App\Modules\Despesa\Models\Despesa;
use Database\Factories\DespesaFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

class FiltroMesReferenciaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @return array{0: array, 1: Despesa, 2: Despesa} */
    private function cenario(): array
    {
        $contexto = $this->criarRedeAutenticada();
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];

        $novembro = DespesaFactory::new()->create($base + ['mes_referencia' => '2026-11-01']);
        $dezembro = DespesaFactory::new()->create($base + ['mes_referencia' => '2026-12-01']);

        return [$contexto, $novembro, $dezembro];
    }

    public function test_filtro_de_mes_mostra_so_os_titulos_daquele_mes(): void
    {
        [, $novembro, $dezembro] = $this->cenario();

        $resp = $this->get(route('despesas.index', ['mes_referencia' => '2026-11']));

        $resp->assertOk();
        $ids = $resp->viewData('despesas')->pluck('id');
        $this->assertTrue($ids->contains($novembro->id));
        $this->assertFalse($ids->contains($dezembro->id));
    }

    public function test_mes_de_referencia_invalido_e_ignorado(): void
    {
        [, $novembro, $dezembro] = $this->cenario();

        foreach (['abc', '2026-13', '2026-00', '2026-11-01'] as $invalido) {
            $resp = $this->get(route('despesas.index', ['mes_referencia' => $invalido]));

            $resp->assertOk();
            $ids = $resp->viewData('despesas')->pluck('id');
            $this->assertTrue($ids->contains($novembro->id), "valor: {$invalido}");
            $this->assertTrue($ids->contains($dezembro->id), "valor: {$invalido}");
        }
    }
}
