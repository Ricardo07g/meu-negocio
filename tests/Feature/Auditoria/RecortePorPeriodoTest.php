<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Requests\FiltrarAuditoriaRequest;
use App\Modules\Auditoria\Support\PeriodoAuditoria;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O periodo que a tela da auditoria aceita (`de`/`ate`, ou `dia` legado): recusas e aceites.
 */
class RecortePorPeriodoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const HOJE = '2026-12-19';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', 'America/Sao_Paulo')->utc());
        $this->a = $this->criarRedeAutenticada();
    }

    public function test_de_maior_que_ate_e_recusado(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '2026-12-10', 'ate' => '2026-12-05']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate' => 'O fim do período deve ser igual ou posterior ao início.']);
    }

    public function test_periodo_de_32_dias_e_recusado_com_a_dica_de_exportar(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '2026-11-18', 'ate' => '2026-12-19']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate' => 'Na tela cabem até 31 dias; para um período maior, use Exportar.']);
    }

    public function test_periodo_de_31_dias_exatos_e_aceito(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '2026-11-19', 'ate' => '2026-12-19']))
            ->assertOk();
    }

    public function test_ate_no_futuro_e_recusado(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '2026-12-18', 'ate' => '2026-12-20']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate']);
    }

    public function test_formato_invalido_e_recusado(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '18/12/2026', 'ate' => '2026-12-19']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['de']);
    }

    public function test_so_de_sem_ate_e_recusado(): void
    {
        $this->getJson(route('auditoria.index', ['de' => '2026-12-18']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate']);
    }

    public function test_sem_parametros_o_periodo_e_hoje(): void
    {
        $this->get(route('auditoria.index'))->assertOk();

        $periodo = $this->periodoDe(['de' => null, 'ate' => null]);
        $this->assertSame([self::HOJE, self::HOJE], [$periodo->de, $periodo->ate]);
    }

    public function test_dia_legado_vira_periodo_de_um_dia(): void
    {
        $this->get(route('auditoria.index', ['dia' => '2026-12-18']))->assertOk();

        $periodo = $this->periodoDe(['dia' => '2026-12-18']);
        $this->assertSame(['2026-12-18', '2026-12-18'], [$periodo->de, $periodo->ate]);
    }

    public function test_de_e_ate_vencem_o_dia_legado(): void
    {
        $periodo = $this->periodoDe(['dia' => '2026-12-18', 'de' => '2026-12-10', 'ate' => '2026-12-12']);

        $this->assertSame(['2026-12-10', '2026-12-12'], [$periodo->de, $periodo->ate]);
    }

    public function test_recusa_numa_visita_volta_para_a_ultima_tela_com_o_erro(): void
    {
        $this->get(route('auditoria.index', ['dia' => '2026-12-17']))->assertOk();

        $this->get(route('auditoria.index', ['de' => '2026-12-10', 'ate' => '2026-12-05']))
            ->assertRedirect(route('auditoria.index', ['dia' => '2026-12-17']))
            ->assertSessionHasErrors('ate');
    }

    /** Roda o request real (validacao incluida) para os parametros dados. */
    private function periodoDe(array $query): PeriodoAuditoria
    {
        $request = FiltrarAuditoriaRequest::create(route('auditoria.index'), 'GET', array_filter($query, fn ($v) => $v !== null));
        $request->setUserResolver(fn () => $this->a['usuario']);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return $request->periodo();
    }
}
