<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Support\PeriodoAuditoria;
use PHPUnit\Framework\TestCase;

/**
 * O periodo da tela da auditoria: atalhos, navegacao (anterior/proximo) e rotulos. Puro —
 * sem banco. "Hoje" fixo: sabado, 19/12/2026.
 */
class PeriodoAuditoriaTest extends TestCase
{
    private const HOJE = '2026-12-19';

    private function p(string $de, string $ate): PeriodoAuditoria
    {
        return new PeriodoAuditoria($de, $ate, self::HOJE);
    }

    /** @return array{0: string, 1: string} */
    private function par(?PeriodoAuditoria $periodo): array
    {
        $this->assertNotNull($periodo);

        return [$periodo->de, $periodo->ate];
    }

    public function test_atalhos_na_ordem_e_com_as_chaves_combinadas(): void
    {
        $this->assertSame(
            ['hoje', 'ontem', 'semana', 'semana_passada', '7_dias', 'mes', 'mes_passado', '30_dias'],
            array_keys(PeriodoAuditoria::atalhos(self::HOJE)),
        );
    }

    public function test_cada_atalho_cobre_o_intervalo_esperado(): void
    {
        $a = PeriodoAuditoria::atalhos(self::HOJE);

        $this->assertSame(['2026-12-19', '2026-12-19'], $this->par($a['hoje']));
        $this->assertSame(['2026-12-18', '2026-12-18'], $this->par($a['ontem']));
        $this->assertSame(['2026-12-14', '2026-12-19'], $this->par($a['semana']));
        $this->assertSame(['2026-12-07', '2026-12-13'], $this->par($a['semana_passada']));
        $this->assertSame(['2026-12-13', '2026-12-19'], $this->par($a['7_dias']));
        $this->assertSame(['2026-12-01', '2026-12-19'], $this->par($a['mes']));
        $this->assertSame(['2026-11-01', '2026-11-30'], $this->par($a['mes_passado']));
        $this->assertSame(['2026-11-20', '2026-12-19'], $this->par($a['30_dias']));
    }

    public function test_rotulo_do_atalho(): void
    {
        $this->assertSame('Hoje', PeriodoAuditoria::rotuloDoAtalho('hoje'));
        $this->assertSame('Ontem', PeriodoAuditoria::rotuloDoAtalho('ontem'));
        $this->assertSame('Esta semana', PeriodoAuditoria::rotuloDoAtalho('semana'));
        $this->assertSame('Semana passada', PeriodoAuditoria::rotuloDoAtalho('semana_passada'));
        $this->assertSame('Últimos 7 dias', PeriodoAuditoria::rotuloDoAtalho('7_dias'));
        $this->assertSame('Este mês', PeriodoAuditoria::rotuloDoAtalho('mes'));
        $this->assertSame('Mês passado', PeriodoAuditoria::rotuloDoAtalho('mes_passado'));
        $this->assertSame('Últimos 30 dias', PeriodoAuditoria::rotuloDoAtalho('30_dias'));
    }

    public function test_atalho_reconhece_cada_atalho_e_devolve_null_para_intervalo_livre(): void
    {
        foreach (PeriodoAuditoria::atalhos(self::HOJE) as $chave => $periodo) {
            $this->assertSame($chave, $periodo->atalho(), $chave);
        }

        $this->assertNull($this->p('2026-12-08', '2026-12-12')->atalho());
    }

    public function test_semana_anterior_a_partir_de_esta_semana_e_a_semana_inteira(): void
    {
        $semana = PeriodoAuditoria::atalhos(self::HOJE)['semana'];

        $this->assertSame(['2026-12-07', '2026-12-13'], $this->par($semana->anterior()));
        $this->assertSame(['2026-11-30', '2026-12-06'], $this->par($semana->anterior()->anterior()));
    }

    public function test_proximo_da_semana_passada_e_cortado_em_hoje(): void
    {
        $passada = PeriodoAuditoria::atalhos(self::HOJE)['semana_passada'];

        $this->assertSame(['2026-12-14', '2026-12-19'], $this->par($passada->proximo()));
    }

    public function test_mes_anterior_e_o_mes_civil_inteiro(): void
    {
        $mes = PeriodoAuditoria::atalhos(self::HOJE)['mes'];

        $this->assertSame(['2026-11-01', '2026-11-30'], $this->par($mes->anterior()));
    }

    public function test_proximo_do_mes_passado_e_cortado_em_hoje(): void
    {
        $passado = PeriodoAuditoria::atalhos(self::HOJE)['mes_passado'];

        $this->assertSame(['2026-12-01', '2026-12-19'], $this->par($passado->proximo()));
    }

    public function test_intervalo_livre_anda_a_quantidade_de_dias_do_proprio_periodo(): void
    {
        $this->assertSame(['2026-12-03', '2026-12-07'], $this->par($this->p('2026-12-08', '2026-12-12')->anterior()));
        $this->assertSame(['2026-12-13', '2026-12-17'], $this->par($this->p('2026-12-08', '2026-12-12')->proximo()));
    }

    public function test_hoje_nao_tem_proximo_e_o_anterior_e_ontem(): void
    {
        $hoje = PeriodoAuditoria::atalhos(self::HOJE)['hoje'];

        $this->assertNull($hoje->proximo());
        $this->assertSame(['2026-12-18', '2026-12-18'], $this->par($hoje->anterior()));
    }

    public function test_rotulo_de_um_dia(): void
    {
        $this->assertSame('Hoje · sábado', $this->p('2026-12-19', '2026-12-19')->rotulo());
        $this->assertSame('Ontem · sexta-feira', $this->p('2026-12-18', '2026-12-18')->rotulo());
        $this->assertSame('quarta-feira', $this->p('2026-12-16', '2026-12-16')->rotulo());
    }

    public function test_rotulo_de_varios_dias(): void
    {
        $this->assertSame('Esta semana', PeriodoAuditoria::atalhos(self::HOJE)['semana']->rotulo());
        $this->assertSame('Semana', $this->p('2026-11-30', '2026-12-06')->rotulo());
        $this->assertSame('Mês', $this->p('2026-10-01', '2026-10-31')->rotulo());
        $this->assertSame('Período', $this->p('2026-12-08', '2026-12-12')->rotulo());
    }

    public function test_datas_de_um_dia_e_de_varios(): void
    {
        $this->assertSame('19/12/2026', $this->p('2026-12-19', '2026-12-19')->datas());
        $this->assertSame('14/12 a 19/12/2026 · 6 dias', $this->p('2026-12-14', '2026-12-19')->datas());
    }

    public function test_datas_na_virada_de_ano_mostram_os_dois_anos(): void
    {
        $this->assertSame('28/12/2025 a 03/01/2026 · 7 dias', $this->p('2025-12-28', '2026-01-03')->datas());
    }

    public function test_dias_um_dia_e_parametros(): void
    {
        $periodo = $this->p('2026-12-14', '2026-12-19');

        $this->assertSame(6, $periodo->dias());
        $this->assertFalse($periodo->umDia());
        $this->assertTrue($this->p('2026-12-19', '2026-12-19')->umDia());
        $this->assertSame(['de' => '2026-12-14', 'ate' => '2026-12-19'], $periodo->parametros());
    }

    public function test_um_dia_nunca_conta_como_semana_ou_mes_inteiro(): void
    {
        $segunda = PeriodoAuditoria::atalhos('2026-12-14')['hoje'];
        $this->assertSame(['2026-12-13', '2026-12-13'], $this->par($segunda->anterior()));

        $primeiro = PeriodoAuditoria::atalhos('2026-12-01')['hoje'];
        $this->assertSame(['2026-11-30', '2026-11-30'], $this->par($primeiro->anterior()));
    }
}
