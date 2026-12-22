<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Relogio;
use Carbon\{Carbon, CarbonImmutable};
use Tests\TestCase;

/**
 * O "hoje" do negocio nao pode virar amanha as 21h de Brasilia (o app roda em UTC).
 */
class RelogioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_as_22h_de_brasilia_hoje_ainda_e_o_dia_local(): void
    {
        // 22h em Sao Paulo = 01h UTC do dia seguinte.
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 01:00:00', 'UTC'));

        $this->assertSame('2026-12-23', today()->toDateString(), 'O app (UTC) ja esta no dia seguinte.');
        $this->assertSame('2026-12-22', Relogio::hoje());
        $this->assertSame('2026-12-22 22:00:00', Relogio::parede());
    }

    public function test_dia_local_em_utc_comeca_as_3h(): void
    {
        [$inicio, $fim] = Relogio::diaEmUtc('2026-12-22');

        $this->assertSame('2026-12-22 03:00:00', $inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-23 03:00:00', $fim->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $inicio->getTimezone()->getName());
    }

    public function test_mes_local_em_utc(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:30:00', 'UTC'));

        // 31/12 22h30 em Sao Paulo: o mes local ainda e dezembro.
        [$inicio, $fim] = Relogio::mesEmUtc();

        $this->assertSame('2026-12-01 03:00:00', $inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 03:00:00', $fim->format('Y-m-d H:i:s'));
    }

    public function test_local_converte_o_instante_para_exibir(): void
    {
        $instante = Carbon::parse('2026-12-22 16:38:00', 'UTC');

        $this->assertSame('13:38', Relogio::local($instante)?->format('H:i'));
        $this->assertNull(Relogio::local(null));
    }
}
