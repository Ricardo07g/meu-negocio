<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Conta\Models\Exportacao;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Traits\RegistraAtividade;
use Carbon\CarbonImmutable;
use Database\Factories\ClienteFactory;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{File, Gate};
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

    /** Dia consultado nos testes de dados: as fixtures (rede, empresa, usuarios) nascem "hoje". */
    private const ONTEM = '2026-11-18';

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

    /** Uma linha na trilha num momento de Sao Paulo, sobre `$sujeito` (que define a rede). */
    private function registrar(
        string $momentoSp,
        Model $sujeito,
        ?Usuario $causer = null,
        string $log = 'alteracoes',
        string $descricao = 'Registro de teste',
    ): Atividade {
        $logger = activity($log)
            ->performedOn($sujeito)
            // Em UTC, como o app grava: o Eloquent formata o Carbon sem converter de fuso.
            ->createdAt(CarbonImmutable::parse($momentoSp, self::SP)->utc());

        $causer !== null ? $logger->causedBy($causer) : $logger->causedByAnonymous();

        return $logger->log($descricao);
    }

    /** @return CursorPaginator<int, Atividade> */
    private function doDia(Rede|int $rede, ?FiltrosAuditoria $filtros = null, ?string $cursor = null, string $dia = self::ONTEM): CursorPaginator
    {
        return app(AuditoriaService::class)->doDia($rede, $dia, $filtros ?? new FiltrosAuditoria, $cursor);
    }

    /** @return list<string> */
    private function descricoes(CursorPaginator $pagina): array
    {
        return collect($pagina->items())->pluck('description')->all();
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

    // ── Consulta do dia: isolamento ───────────────────────────────────────

    public function test_admin_de_outra_rede_nao_ve_nada_da_primeira(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Feito na rede A');
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $a['usuario'], descricao: 'Outro na rede A');
        $this->registrar(self::ONTEM.' 12:00', $b['empresa'], $b['usuario'], descricao: 'Feito na rede B');

        $this->actingAs($b['usuario']);
        $this->get(route('auditoria.index', ['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Feito na rede B')
            ->assertDontSee('Feito na rede A')
            ->assertDontSee('Outro na rede A');

        // Nem pedindo a rede A pelo service: o escopo de leitura de quem esta logado tambem fecha.
        $this->assertSame([], $this->descricoes($this->doDia($a['rede'])));

        $this->actingAs($a['usuario']);
        $this->assertSame(['Outro na rede A', 'Feito na rede A'], $this->descricoes($this->doDia($a['rede'])));
    }

    /** Console, fila e cron nao tem usuario logado: o escopo do model nao filtra — a rede informada sim. */
    public function test_sem_usuario_logado_a_consulta_filtra_pela_rede_informada(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Feito na rede A');
        $this->registrar(self::ONTEM.' 12:00', $b['empresa'], $b['usuario'], descricao: 'Feito na rede B');

        $this->assertGuest();
        $this->assertSame(['Feito na rede A'], $this->descricoes($this->doDia($a['rede']->id)));
        $this->assertSame(['Feito na rede B'], $this->descricoes($this->doDia($b['rede'])));
    }

    // ── Consulta do dia: o dia de Sao Paulo ───────────────────────────────

    public function test_o_dia_vai_da_meia_noite_as_23h59_de_sao_paulo_mais_recentes_primeiro(): void
    {
        $a = $this->criarRede('a');
        $this->registrar('2026-11-17 23:59:59', $a['empresa'], $a['usuario'], descricao: 'Antevespera 23h59');
        $this->registrar(self::ONTEM.' 00:00:00', $a['empresa'], $a['usuario'], descricao: 'Ontem 00h00');
        $this->registrar(self::ONTEM.' 23:59:00', $a['empresa'], $a['usuario'], descricao: 'Ontem 23h59');
        $this->registrar('2026-11-19 00:01:00', $a['empresa'], $a['usuario'], descricao: 'Hoje 00h01');

        $this->assertSame(['Ontem 23h59', 'Ontem 00h00'], $this->descricoes($this->doDia($a['rede'])));
    }

    public function test_no_mesmo_segundo_a_ultima_gravada_vem_primeiro(): void
    {
        $a = $this->criarRede('a');
        $this->registrar(self::ONTEM.' 10:00:00', $a['empresa'], $a['usuario'], descricao: 'Primeira');
        $this->registrar(self::ONTEM.' 10:00:00', $a['empresa'], $a['usuario'], descricao: 'Segunda');

        $this->assertSame(['Segunda', 'Primeira'], $this->descricoes($this->doDia($a['rede'])));
    }

    public function test_quem_fez_vem_carregado_junto(): void
    {
        $a = $this->criarRede('a');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario']);

        $atividade = $this->doDia($a['rede'])->items()[0];

        $this->assertTrue($atividade->relationLoaded('causer'));
        $this->assertTrue($atividade->causer->is($a['usuario']));
    }

    // ── Consulta do dia: filtros ──────────────────────────────────────────

    public function test_filtra_por_categoria(): void
    {
        $a = $this->criarRede('a');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], 'alteracoes', 'Alterou');
        $this->registrar(self::ONTEM.' 11:00', $a['usuario'], $a['usuario'], 'acessos', 'Entrou');
        $this->registrar(self::ONTEM.' 12:00', $a['empresa'], $a['usuario'], 'exportacoes', 'Exportou');

        $this->assertSame(['Entrou'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(categoria: CategoriaAuditoria::Acessos))));
        $this->assertSame(['Exportou'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(categoria: CategoriaAuditoria::Exportacoes))));
        $this->assertSame(['Alterou'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(categoria: CategoriaAuditoria::Alteracoes))));
    }

    public function test_filtra_por_modulo(): void
    {
        $a = $this->criarRede('a');
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $this->registrar(self::ONTEM.' 10:00', $cliente, $a['usuario'], descricao: 'Mexeu no cliente');
        $this->registrar(self::ONTEM.' 11:00', $a['usuario'], $a['usuario'], descricao: 'Mexeu no usuario');
        $this->registrar(self::ONTEM.' 12:00', $a['empresa'], $a['usuario'], descricao: 'Mexeu na unidade');

        $this->assertSame(['Mexeu no cliente'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(modulo: ModuloAuditoria::Clientes))));
        $this->assertSame(['Mexeu no usuario'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(modulo: ModuloAuditoria::Usuarios))));
        $this->assertSame(['Mexeu na unidade'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(modulo: ModuloAuditoria::Unidades))));
        $this->assertSame([], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(modulo: ModuloAuditoria::Vendas))));
    }

    public function test_filtra_por_pessoa(): void
    {
        $a = $this->criarRede('a');
        $recepcao = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Feito pelo Admin');
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $recepcao, descricao: 'Feito pela recepcao');
        $this->registrar(self::ONTEM.' 12:00', $a['usuario'], null, 'acessos', 'Tentativa sem login');

        $this->assertSame(['Feito pela recepcao'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(pessoa: $recepcao->id))));
        $this->assertSame(['Feito pelo Admin'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(pessoa: $a['usuario']->id))));
    }

    public function test_filtra_por_unidade(): void
    {
        $a = $this->criarRede('a');
        $filial = $this->criarEmpresaExtra($a['rede']->id, 'Filial');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Na matriz');
        $this->registrar(self::ONTEM.' 11:00', $filial, $a['usuario'], descricao: 'Na filial');

        $this->assertSame(['Na filial'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(unidade: $filial->id))));
        $this->assertSame(['Na matriz'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(unidade: $a['empresa']->id))));
    }

    public function test_os_filtros_chegam_pela_tela(): void
    {
        $a = $this->criarRedeAutenticada();
        $recepcao = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Feito pelo Admin');
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $recepcao, descricao: 'Feito pela recepcao');

        $this->get(route('auditoria.index', ['dia' => self::ONTEM, 'pessoa' => $recepcao->id, 'categoria' => 'alteracoes', 'modulo' => 'unidades', 'unidade' => $a['empresa']->id]))
            ->assertOk()
            ->assertSee('Feito pela recepcao')
            ->assertDontSee('Feito pelo Admin');
    }

    /** Model auditado fora do mapa de modulos sumiria do filtro sem ninguem perceber. */
    public function test_todo_model_auditado_pertence_a_um_modulo_do_filtro(): void
    {
        $auditados = collect(File::glob(app_path('Modules/*/Models/*.php')))
            ->map(fn (string $arquivo) => 'App\\Modules\\'.basename(dirname($arquivo, 2)).'\\Models\\'.basename($arquivo, '.php'))
            ->filter(fn (string $classe) => class_exists($classe) && in_array(RegistraAtividade::class, class_uses_recursive($classe), true))
            // Registros manuais (diff legivel) sobre models sem o trait.
            ->push(PerfilAcesso::class, Exportacao::class);

        $this->assertGreaterThan(15, $auditados->count());

        foreach ($auditados as $classe) {
            $this->assertNotNull(
                ModuloAuditoria::doTipoDeRegistro((new $classe)->getMorphClass()),
                "{$classe} e auditado mas nao pertence a nenhum modulo do filtro.",
            );
        }

        $mapeados = collect(ModuloAuditoria::cases())->flatMap(fn (ModuloAuditoria $m) => $m->models());
        $this->assertSame($mapeados->count(), $mapeados->unique()->count(), 'Um model so pode estar num modulo.');
    }

    // ── Consulta do dia: paginacao por cursor ─────────────────────────────

    public function test_pagina_de_50_em_50_pelo_cursor(): void
    {
        $a = $this->criarRede('a');
        for ($i = 0; $i < 51; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: "Registro {$i}");
        }

        $primeira = $this->doDia($a['rede']);
        $this->assertCount(50, $primeira->items());
        $this->assertNotNull($primeira->nextCursor());
        $this->assertSame('Registro 50', $primeira->items()[0]->description);

        $segunda = $this->doDia($a['rede'], cursor: $primeira->nextCursor()->encode());
        $this->assertSame(['Registro 0'], $this->descricoes($segunda));
        $this->assertNull($segunda->nextCursor());
    }

    public function test_carregar_mais_pela_tela_mantem_o_dia(): void
    {
        $a = $this->criarRedeAutenticada();
        for ($i = 0; $i < 51; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: "Registro {$i}");
        }
        $cursor = $this->doDia($a['rede'])->nextCursor()->encode();

        $this->get(route('auditoria.index', ['dia' => self::ONTEM, 'cursor' => $cursor]))
            ->assertOk()
            ->assertViewHas('atividades', fn (CursorPaginator $p) => $this->descricoes($p) === ['Registro 0']);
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
