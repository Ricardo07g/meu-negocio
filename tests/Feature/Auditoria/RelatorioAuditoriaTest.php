<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Relatorio diario da auditoria: so o Admin consulta, so a propria rede aparece, e o "dia"
 * e o de Sao Paulo (o app roda em UTC).
 */
class RelatorioAuditoriaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    protected function setUp(): void
    {
        parent::setUp();

        // "Hoje" fixo: 19/11/2026, 15h em Sao Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-11-19 15:00:00', self::SP));
    }

    /** Usuario da rede com um perfil customizado que tem TODAS as permissoes do sistema. */
    private function usuarioComTodasAsPermissoes(Rede $rede, Empresa $empresa): Usuario
    {
        $usuario = $this->criarUsuarioComum($rede, $empresa, 'Gerente');
        $this->garantirRole('Gerente', $rede)->syncPermissions(PerfilAcesso::admin()->permissions);

        return $usuario->fresh();
    }

    // ── Acesso ────────────────────────────────────────────────────────────

    public function test_admin_abre_o_relatorio_do_dia(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('auditoria.index'))->assertOk()->assertViewIs('auditoria::index');
    }

    public function test_usuario_sem_o_perfil_admin_recebe_403_mesmo_com_todas_as_permissoes(): void
    {
        $a = $this->criarRede('a');
        $this->actingAs($this->usuarioComTodasAsPermissoes($a['rede'], $a['empresa']));

        $this->get(route('auditoria.index'))->assertForbidden();
    }

    public function test_visitante_sem_login_e_levado_ao_login(): void
    {
        $this->get(route('auditoria.index'))->assertRedirect(route('login'));
    }

    public function test_so_o_admin_ve_e_exporta_a_auditoria(): void
    {
        $a = $this->criarRede('a');
        $gerente = $this->usuarioComTodasAsPermissoes($a['rede'], $a['empresa']);

        $this->assertTrue(Gate::forUser($a['usuario'])->allows('viewAny', Atividade::class));
        $this->assertTrue(Gate::forUser($a['usuario'])->allows('exportar', Atividade::class));
        $this->assertFalse(Gate::forUser($gerente)->allows('viewAny', Atividade::class));
        $this->assertFalse(Gate::forUser($gerente)->allows('exportar', Atividade::class));
    }

    public function test_usuario_sem_o_perfil_admin_recebe_403_antes_de_validar_os_filtros(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $this->actingAs($this->usuarioComTodasAsPermissoes($a['rede'], $a['empresa']));

        $this->getJson(route('auditoria.index', ['pessoa' => $b['usuario']->id]))->assertForbidden();
    }

    // ── Filtros validados contra a propria rede ───────────────────────────

    public function test_filtro_de_pessoa_de_outra_rede_e_recusado(): void
    {
        $this->criarRedeAutenticada();
        $b = $this->criarRede('b');

        $this->getJson(route('auditoria.index', ['pessoa' => $b['usuario']->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pessoa');
    }

    public function test_filtro_de_unidade_de_outra_rede_e_recusado(): void
    {
        $this->criarRedeAutenticada();
        $b = $this->criarRede('b');

        $this->getJson(route('auditoria.index', ['unidade' => $b['empresa']->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unidade');
    }

    public function test_filtros_de_pessoa_e_unidade_da_propria_rede_sao_aceitos(): void
    {
        $a = $this->criarRedeAutenticada();

        $this->get(route('auditoria.index', ['pessoa' => $a['usuario']->id, 'unidade' => $a['empresa']->id]))
            ->assertOk();
    }

    public function test_dia_futuro_e_recusado(): void
    {
        $this->criarRedeAutenticada();

        $this->getJson(route('auditoria.index', ['dia' => '2026-11-20']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dia');
        $this->get(route('auditoria.index', ['dia' => '2026-11-19']))->assertOk();
    }

    /** As 22h de Sao Paulo o UTC ja esta no dia seguinte — que continua sendo futuro aqui. */
    public function test_amanha_de_sao_paulo_e_recusado_mesmo_quando_ja_e_amanha_em_utc(): void
    {
        $this->criarRedeAutenticada();
        $this->travelTo(CarbonImmutable::parse('2026-11-19 22:00:00', self::SP));

        $this->getJson(route('auditoria.index', ['dia' => '2026-11-20']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dia');
    }

    public function test_dia_fora_do_formato_e_recusado(): void
    {
        $this->criarRedeAutenticada();

        $this->getJson(route('auditoria.index', ['dia' => '19/11/2026']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dia');
    }

    public function test_categoria_e_modulo_desconhecidos_sao_recusados(): void
    {
        $this->criarRedeAutenticada();

        $this->getJson(route('auditoria.index', ['categoria' => 'default', 'modulo' => 'planos']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['categoria', 'modulo']);
    }
}
