<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\DiaLocal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * O "dia" de quem usa o sistema e o do fuso dele, nao o dia UTC em que o app roda:
 * as bordas sao meia-noite local, convertidas para UTC (como `created_at` e gravado).
 */
class DiaLocalTest extends TestCase
{
    private const SP = 'America/Sao_Paulo';

    private function utc(string $momento): string
    {
        return CarbonImmutable::parse($momento, 'UTC')->toDateTimeString();
    }

    public function test_dia_em_texto_vai_da_meia_noite_local_ate_a_meia_noite_seguinte_em_utc(): void
    {
        [$inicio, $fim] = DiaLocal::intervaloUtc('2026-11-19', self::SP);

        $this->assertSame($this->utc('2026-11-19 03:00:00'), $inicio->toDateTimeString());
        $this->assertSame($this->utc('2026-11-20 03:00:00'), $fim->toDateTimeString());
    }

    public function test_as_bordas_voltam_em_utc(): void
    {
        [$inicio, $fim] = DiaLocal::intervaloUtc('2026-11-19', self::SP);

        $this->assertSame('UTC', $inicio->getTimezone()->getName());
        $this->assertSame('UTC', $fim->getTimezone()->getName());
    }

    public function test_23h30_de_sao_paulo_cai_no_dia_de_sao_paulo_e_nao_no_dia_utc(): void
    {
        // 23h30 de 19/11 em Sao Paulo ja e 20/11 em UTC.
        $instante = CarbonImmutable::parse('2026-11-20 02:30:00', 'UTC');

        [$inicio, $fim] = DiaLocal::intervaloUtc($instante, self::SP);

        $this->assertSame($this->utc('2026-11-19 03:00:00'), $inicio->toDateTimeString());
        $this->assertSame($this->utc('2026-11-20 03:00:00'), $fim->toDateTimeString());
        $this->assertTrue($instante->greaterThanOrEqualTo($inicio) && $instante->lessThan($fim));
    }

    public function test_a_virada_do_dia_em_utc_nao_vira_o_dia_local(): void
    {
        // 00h10 UTC de 20/11 = 21h10 de 19/11 em Sao Paulo; 03h00 UTC = meia-noite local.
        [$antes] = DiaLocal::intervaloUtc(CarbonImmutable::parse('2026-11-20 00:10:00', 'UTC'), self::SP);
        [$depois] = DiaLocal::intervaloUtc(CarbonImmutable::parse('2026-11-20 03:00:00', 'UTC'), self::SP);

        $this->assertSame($this->utc('2026-11-19 03:00:00'), $antes->toDateTimeString());
        $this->assertSame($this->utc('2026-11-20 03:00:00'), $depois->toDateTimeString());
    }

    public function test_instante_em_outro_fuso_e_lido_pelo_momento_e_nao_pelo_relogio(): void
    {
        // 10h de 19/11 em Toquio = 01h UTC de 19/11 = 22h de 18/11 em Sao Paulo.
        [$inicio] = DiaLocal::intervaloUtc(CarbonImmutable::parse('2026-11-19 10:00:00', 'Asia/Tokyo'), self::SP);

        $this->assertSame($this->utc('2026-11-18 03:00:00'), $inicio->toDateTimeString());
    }

    public function test_o_fim_e_exatamente_o_inicio_do_dia_seguinte(): void
    {
        [, $fim] = DiaLocal::intervaloUtc('2026-11-19', self::SP);
        [$inicioDoSeguinte] = DiaLocal::intervaloUtc('2026-11-20', self::SP);

        $this->assertTrue($fim->equalTo($inicioDoSeguinte));
    }

    /**
     * O Brasil nao tem horario de verao desde 2019; um fuso que tem prova que o calculo
     * segue o fuso informado, e nao um deslocamento fixo de -3h.
     */
    public function test_segue_o_fuso_informado_no_dia_que_o_horario_de_verao_termina(): void
    {
        [$inicio, $fim] = DiaLocal::intervaloUtc('2026-11-01', 'America/New_York');

        $this->assertSame($this->utc('2026-11-01 04:00:00'), $inicio->toDateTimeString());
        $this->assertSame($this->utc('2026-11-02 05:00:00'), $fim->toDateTimeString());
        $this->assertSame(25, (int) $inicio->diffInHours($fim));
    }

    public function test_segue_o_fuso_informado_no_dia_que_o_horario_de_verao_comeca(): void
    {
        [$inicio, $fim] = DiaLocal::intervaloUtc('2026-03-08', 'America/New_York');

        $this->assertSame($this->utc('2026-03-08 05:00:00'), $inicio->toDateTimeString());
        $this->assertSame($this->utc('2026-03-09 04:00:00'), $fim->toDateTimeString());
        $this->assertSame(23, (int) $inicio->diffInHours($fim));
    }

    /**
     * O fuso e sempre de quem chama (`ia.fuso`, `auditoria.fuso`): um padrao aqui seria uma
     * segunda fonte da verdade, que ficaria para tras quando a configuracao mudasse.
     */
    public function test_o_fuso_e_obrigatorio_e_nao_ha_padrao_escondido(): void
    {
        $this->expectException(\ArgumentCountError::class);

        DiaLocal::intervaloUtc('2026-11-19'); // @phpstan-ignore arguments.count
    }

    public function test_dia_em_texto_fora_do_formato_ano_mes_dia_e_recusado(): void
    {
        foreach (['19/11/2026', '2026-02-30', 'amanha', ''] as $invalido) {
            try {
                DiaLocal::intervaloUtc($invalido, self::SP);
                $this->fail("O dia \"{$invalido}\" deveria ser recusado.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
