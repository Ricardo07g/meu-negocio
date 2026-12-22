<?php

declare(strict_types=1);

namespace Tests\Feature\Despesa;

use App\Modules\Despesa\Models\{Despesa, ParcelaDespesa};
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{DespesaFactory, ParcelaDespesaFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Contas a pagar no relogio de quem usa (Sao Paulo), com o app em UTC.
 *
 * As 22h de Brasilia o `today()` do app ja e o dia seguinte: a parcela que vence hoje nao
 * pode virar "vencida" e o formulario nao pode sugerir a data (ou o mes) de amanha.
 */
class FusoLocalTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        // 22h de 22/12 em Sao Paulo.
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 01:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Despesa, 1: ParcelaDespesa} */
    private function despesaComParcela(array $contexto, string $vencimento): array
    {
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];

        $despesa = DespesaFactory::new()->aPrazo()->create($base + ['valor_total' => 200.00]);
        $parcela = ParcelaDespesaFactory::new()->pendente()->create($base + [
            'despesa_id' => $despesa->id,
            'valor' => 200.00,
            'data_vencimento' => $vencimento,
        ]);

        return [$despesa, $parcela];
    }

    public function test_parcela_que_vence_hoje_nao_entra_nas_vencidas(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [$venceHoje, $parcelaDeHoje] = $this->despesaComParcela($contexto, '2026-12-22');
        [$venceuOntem] = $this->despesaComParcela($contexto, '2026-12-21');

        $ids = fn (array $filtro): array => $this->get(route('despesas.index', $filtro))
            ->assertOk()
            ->viewData('despesas')->pluck('id')->all();

        $this->assertSame([$venceuOntem->id], $ids(['status' => 'vencidas']));
        $this->assertSame([$venceuOntem->id], $ids(['situacao' => 'vencida']));
        $this->assertSame([$venceHoje->id], $ids(['situacao' => 'em_dia']));

        $this->assertFalse($parcelaDeHoje->fresh()->estaVencida());
    }

    public function test_tela_de_pagar_parcela_nao_acusa_atraso_no_dia_do_vencimento(): void
    {
        $contexto = $this->criarRedeAutenticada();
        [, $parcela] = $this->despesaComParcela($contexto, '2026-12-22');

        $this->get(route('parcelas-despesa.baixa-form', $parcela))
            ->assertOk()
            ->assertDontSee('Parcela em atraso');
    }

    public function test_formulario_sugere_dia_e_mes_locais_na_virada_do_ano(): void
    {
        // 31/12 as 22h em Sao Paulo: em UTC ja e 01/01 do ano seguinte.
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:00:00', 'UTC'));
        $this->criarRedeAutenticada();

        $this->get(route('despesas.create'))
            ->assertOk()
            ->assertSee('value="2026-12-31"', false)   // emissao e primeiro vencimento
            ->assertSee('value="2026-12"', false)      // competencia
            ->assertDontSee('2027-01');
    }
}
