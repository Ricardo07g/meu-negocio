<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant;

use App\Modules\Tenant\Actions\{EncerrarTrialAction, RenovarTrialAction};
use App\Modules\Tenant\Models\{Empresa, Fatura, Plano};
use Carbon\{Carbon, CarbonImmutable};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Teste gratuito e fatura no calendario de quem usa (Sao Paulo), com o app em UTC.
 *
 * `trial_expira_em` e data: o teste vale ate o fim DESSE dia local. Com o fim do dia em
 * UTC, ele acabava (e a unidade caia para o Gratis) as 21h de Brasilia do ultimo dia.
 */
class TrialNoFusoLocalTest extends TestCase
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

    public function test_teste_que_acaba_hoje_ainda_vale_as_22h(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $empresa = $contexto['empresa'];
        $pro = Plano::where('slug', Plano::PRO)->firstOrFail();
        $empresa->update(['trial_expira_em' => '2026-12-22']);

        $this->assertTrue($empresa->fresh()->emTrial());
        $this->assertSame(0, $empresa->fresh()->diasRestantesTrial());
        $this->assertSame(0, app(EncerrarTrialAction::class)->executar());

        // A rede de seguranca do middleware tambem nao rebaixa antes da meia-noite local.
        $this->get(route('assinatura.index'))->assertOk();
        $this->assertSame($pro->id, $empresa->fresh()->plano_id);
    }

    public function test_teste_acaba_na_meia_noite_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $empresa = $contexto['empresa'];
        $gratis = Plano::where('slug', Plano::GRATIS)->firstOrFail();
        $empresa->update(['trial_expira_em' => '2026-12-22']);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 03:00:01', 'UTC')); // 23/12 00:00:01 local

        $this->assertFalse($empresa->fresh()->emTrial());
        $this->assertSame(1, app(EncerrarTrialAction::class)->executar());
        $this->assertSame($gratis->id, $empresa->fresh()->plano_id);
    }

    public function test_renovar_as_22h_conta_os_15_dias_a_partir_do_dia_local(): void
    {
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $empresa = $contexto['empresa'];

        app(RenovarTrialAction::class)->executar($empresa);

        $empresa->refresh();
        $this->assertSame('2027-01-06', $empresa->trial_expira_em->toDateString(), '22/12 + 15 dias, nao 23/12 + 15.');
        $this->assertSame(Empresa::DIAS_DE_TRIAL, $empresa->diasRestantesTrial());
    }

    public function test_upgrade_as_22h_de_31_12_recai_na_fatura_de_dezembro(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 01:00:00', 'UTC')); // 31/12 22h local

        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $this->actingAs($contexto['usuario']);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);
        $pro = Plano::where('slug', Plano::PRO)->firstOrFail();

        $this->post(route('assinatura.transicionar'), [
            'empresa_id' => $contexto['empresa']->id,
            'plano_id' => $pro->id,
        ])->assertSessionHas('sucesso');

        $fatura = Fatura::where('rede_id', $contexto['rede']->id)->sole();
        $this->assertSame('2026-12', $fatura->referencia);
        $this->assertSame('2026-12-31', $fatura->vencimento->toDateString());
        // Ultimo dia do mes: 30 dias no Gratis + 1 no Pro.
        $this->assertEqualsWithDelta(round((float) $pro->preco_por_licenca / 31, 2), (float) $fatura->valor, 0.01);
    }
}
