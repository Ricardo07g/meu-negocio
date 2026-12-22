<?php

declare(strict_types=1);

namespace Tests\Feature\Estoque;

use App\Modules\Estoque\Models\MovimentoEstoque;
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{MovimentoEstoqueFactory, ProdutoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Historico de movimentos no dia de quem usa. `created_at` e instante em UTC: filtrar com
 * `whereDate` cortava o dia as 21h de Brasilia, e a hora exibida saia 3h adiantada.
 */
class MovimentosNoFusoLocalTest extends TestCase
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

    private function movimentoEm(array $contexto, string $instanteUtc): MovimentoEstoque
    {
        $movimento = MovimentoEstoqueFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'produto_id' => ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id])->id,
        ]);
        DB::table('movimentos_estoque')->where('id', $movimento->id)->update(['created_at' => $instanteUtc]);

        return $movimento;
    }

    /** @return list<int> */
    private function idsListados(array $filtros): array
    {
        return $this->get(route('movimentos-estoque.index', $filtros))->assertOk()
            ->viewData('movimentos')->pluck('id')->sort()->values()->all();
    }

    public function test_filtro_hoje_pega_o_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $ontemAs23h = $this->movimentoEm($contexto, '2026-12-22 02:00:00');  // 21/12 23h local
        $hojeAs20h30 = $this->movimentoEm($contexto, '2026-12-22 23:30:00'); // 22/12 20h30 local
        $hojeAs22h = $this->movimentoEm($contexto, '2026-12-23 01:00:00');   // 22/12 22h local

        $this->assertSame([$hojeAs20h30->id, $hojeAs22h->id], $this->idsListados(['periodo_preset' => 'hoje']));
        $this->assertSame([$ontemAs23h->id], $this->idsListados(['data_inicio' => '2026-12-21', 'data_fim' => '2026-12-21']));
    }

    public function test_hora_do_movimento_aparece_no_fuso_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->movimentoEm($contexto, '2026-12-22 23:30:00');

        $this->get(route('movimentos-estoque.index'))
            ->assertOk()
            ->assertSee('22/12/2026 20:30')
            ->assertDontSee('22/12/2026 23:30');
    }

    public function test_data_invalida_no_filtro_e_ignorada(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $movimento = $this->movimentoEm($contexto, '2026-12-22 23:30:00');

        $this->assertSame([$movimento->id], $this->idsListados(['data_inicio' => 'ontem']));
    }
}
