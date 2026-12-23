<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{StatusAgendamento, StatusDespesa, StatusPagamento};
use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, PontoDeAtencao, ResumoDoDia, ResumoDoPeriodo};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, ModuloAuditoria, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Conta\Models\Exportacao;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use App\Modules\Seguranca\Configuracoes\Itens\ConfirmacaoDaRede;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Actions\CriarUsuarioAction;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Services\UsuarioService;
use App\Traits\RegistraAtividade;
use Carbon\CarbonImmutable;
use Database\Factories\{AgendamentoFactory, BaixaPagamentoFactory, ClienteFactory, DespesaFactory, PagamentoFactory, ParcelaPagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{File, Gate};
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\{CriaTenant, DoisFatores};
use Tests\TestCase;

/**
 * Relatorio diario da auditoria: so o Admin consulta, so a propria rede aparece, e o "dia"
 * e o de Sao Paulo (o app roda em UTC).
 */
class RelatorioAuditoriaTest extends TestCase
{
    use CriaTenant;
    use DoisFatores;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** Dia consultado nos testes de dados: as fixtures (rede, empresa, usuarios) nascem "hoje". */
    private const ONTEM = '2026-11-18';

    protected function setUp(): void
    {
        parent::setUp();

        // "Hoje" fixo: 19/11/2026, 15h em Sao Paulo. O relogio vai sempre em UTC, como o app
        // roda: num fuso diferente, o Carbon passaria a ler as datas do banco nesse fuso.
        $this->travelTo(CarbonImmutable::parse('2026-11-19 15:00:00', self::SP)->utc());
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
        return app(AuditoriaService::class)->paginaDoPeriodo($rede, $dia, $dia, $filtros ?? new FiltrosAuditoria, $cursor);
    }

    /** @return list<string> */
    private function descricoes(CursorPaginator $pagina): array
    {
        return collect($pagina->items())->pluck('description')->all();
    }

    private function resumo(Rede|int $rede, ?FiltrosAuditoria $filtros = null, string $dia = self::ONTEM): ResumoDoDia
    {
        return app(AuditoriaService::class)->resumoDoDia($rede, $dia, $filtros ?? new FiltrosAuditoria);
    }

    /** Leva o relogio para um momento de ONTEM em Sao Paulo: o que for feito agora cai no dia consultado. */
    private function ontemAs(string $hora): void
    {
        $this->travelTo(CarbonImmutable::parse(self::ONTEM.' '.$hora, self::SP)->utc());
    }

    /** Uma operacao (um lote), como o middleware faz numa requisicao de escrita. */
    private function numaOperacao(callable $acao): void
    {
        LogBatch::startBatch();

        try {
            $acao();
        } finally {
            LogBatch::endBatch();
        }
    }

    /** @return list<TipoPontoDeAtencao> tipos do primeiro ponto da lista */
    private function tiposDoPrimeiroPonto(ResumoDoDia $resumo): array
    {
        return $resumo->pontos->first()?->tipos ?? [];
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

    /** Pedido JSON com falha inesperada responde JSON (o `tratarErro` devolve JsonResponse). */
    public function test_falha_inesperada_num_pedido_json_responde_json_com_a_mensagem_generica(): void
    {
        $this->criarRedeAutenticada();
        $this->mock(AuditoriaService::class)->shouldReceive('paginaDoPeriodo')->andThrow(new \RuntimeException('falha simulada'));

        $this->getJson(route('auditoria.index'))
            ->assertStatus(500)
            ->assertExactJson(['erro' => 'Ocorreu um erro inesperado. Tente novamente.']);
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

    /** O fuso do dia e o da configuracao (`auditoria.fuso`), sem um segundo padrao escondido. */
    public function test_o_dia_segue_o_fuso_configurado_da_auditoria(): void
    {
        config(['auditoria.fuso' => 'Asia/Tokyo']);
        $a = $this->criarRede('a');
        // 18/11 23h em Sao Paulo = 19/11 11h em Toquio; 18/11 10h em Sao Paulo = 18/11 22h em Toquio.
        $this->registrar(self::ONTEM.' 23:00:00', $a['empresa'], $a['usuario'], descricao: 'Ja e 19 em Toquio');
        $this->registrar(self::ONTEM.' 10:00:00', $a['empresa'], $a['usuario'], descricao: 'Ainda 18 em Toquio');

        $this->assertSame(['Ainda 18 em Toquio'], $this->descricoes($this->doDia($a['rede'])));
    }

    public function test_no_mesmo_segundo_a_ultima_gravada_vem_primeiro(): void
    {
        $a = $this->criarRede('a');
        $this->registrar(self::ONTEM.' 10:00:00', $a['empresa'], $a['usuario'], descricao: 'Primeira');
        $this->registrar(self::ONTEM.' 10:00:00', $a['empresa'], $a['usuario'], descricao: 'Segunda');

        $this->assertSame(['Segunda', 'Primeira'], $this->descricoes($this->doDia($a['rede'])));
    }

    /**
     * Quem fez sai das colunas da propria linha (`causer_nome`, `causer_id`), nao da relacao:
     * a pagina e os pontos do dia nao carregam o usuario — nem junto, nem linha a linha.
     */
    public function test_a_pagina_e_os_pontos_sao_narrados_sem_carregar_quem_fez(): void
    {
        $a = $this->criarRede('a');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Alterou');
        activity('alteracoes')->performedOn($a['empresa'])->causedBy($a['usuario'])->event('deleted')
            ->createdAt(CarbonImmutable::parse(self::ONTEM.' 11:00', self::SP)->utc())->log('deleted');

        Model::preventLazyLoading();

        try {
            $pagina = $this->doDia($a['rede']);
            $resumo = $this->resumo($a['rede']);
            $narrador = app(Narrador::class);
            $linhas = $narrador->narrar($pagina->items(), (int) $a['rede']->id);
            $pontos = $narrador->narrarPontos($resumo->pontos, (int) $a['rede']->id);
        } finally {
            Model::preventLazyLoading(false);
        }

        $this->assertFalse($pagina->items()[0]->relationLoaded('causer'));
        $this->assertFalse($resumo->pontos->first()->atividade->relationLoaded('causer'));
        $this->assertSame([$a['usuario']->nome, $a['usuario']->nome], $linhas->pluck('pessoa')->all());
        $this->assertSame($a['usuario']->nome, $pontos->first()['linha']->pessoa);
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

    /**
     * Filtrar uma pessoa mostra o que ela fez e as tentativas de entrar na conta DELA (sem
     * login, com a conta como registro afetado) — o dono quer ver "tentaram entrar como Maria".
     */
    public function test_filtra_por_pessoa_com_as_tentativas_de_entrada_na_conta_dela(): void
    {
        $a = $this->criarRede('a');
        $recepcao = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario'], descricao: 'Feito pelo Admin');
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $recepcao, descricao: 'Feito pela recepcao');
        $this->registrar(self::ONTEM.' 12:00', $a['usuario'], null, 'acessos', DescricaoAtividade::SenhaIncorreta->value);
        $this->registrar(self::ONTEM.' 13:00', $a['usuario'], null, 'alteracoes', 'Alteracao sem login no cadastro do Admin');

        $this->assertSame(['Feito pela recepcao'], $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(pessoa: $recepcao->id))));
        $this->assertSame(
            [DescricaoAtividade::SenhaIncorreta->value, 'Feito pelo Admin'],
            $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(pessoa: $a['usuario']->id))),
        );
    }

    public function test_tentativas_na_conta_da_pessoa_entram_no_resumo_filtrado_mas_nao_no_por_pessoa(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->ontemAs('10:00');

        $this->post(route('logout'));
        $this->post(route('login'), ['email' => $a['usuario']->email, 'password' => 'senha-errada']);

        $resumo = $this->resumo($a['rede'], new FiltrosAuditoria(pessoa: $a['usuario']->id));
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::EntradaFalha->value]);
        $this->assertSame([$a['usuario']->id], $resumo->porPessoa->pluck('id')->all(), 'a saida conta para quem saiu; a tentativa nao tem autor');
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

    // ── Resumo do dia ─────────────────────────────────────────────────────

    public function test_resumo_conta_atividades_operacoes_e_o_que_cada_pessoa_fez(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $recepcao = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');

        $this->numaOperacao(function () use ($a): void {
            $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario']);
            $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario']);
        });
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $a['usuario']);
        $this->registrar(self::ONTEM.' 12:00', $a['empresa'], $recepcao);
        $this->registrar(self::ONTEM.' 13:00', $a['usuario'], null, 'acessos', 'Tentativa de entrada com senha incorreta');
        // Fora da conta: outro dia e outra rede.
        $this->registrar('2026-11-17 12:00', $a['empresa'], $a['usuario']);
        $this->registrar(self::ONTEM.' 12:00', $b['empresa'], $b['usuario']);

        $resumo = $this->resumo($a['rede']);

        $this->assertSame(5, $resumo->atividades);
        $this->assertSame(4, $resumo->operacoes, 'as duas linhas do mesmo lote sao uma operacao');
        $this->assertSame([
            ['id' => $a['usuario']->id, 'nome' => $a['usuario']->nome, 'atividades' => 3, 'operacoes' => 2, 'atencao' => 0],
            ['id' => $recepcao->id, 'nome' => $recepcao->nome, 'atividades' => 1, 'operacoes' => 1, 'atencao' => 0],
        ], $resumo->porPessoa->all());
    }

    public function test_por_pessoa_traz_o_nome_atual_e_quem_ja_saiu_da_equipe(): void
    {
        $a = $this->criarRede('a');
        $renomeada = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $removida = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $renomeada);
        $this->registrar(self::ONTEM.' 11:00', $a['empresa'], $removida);

        $renomeada->update(['nome' => 'Maria Atual']);
        $removida->delete();

        $nomes = $this->resumo($a['rede'])->porPessoa->pluck('nome', 'id');

        $this->assertSame('Maria Atual', $nomes[$renomeada->id]);
        $this->assertSame($removida->nome, $nomes[$removida->id]);
    }

    public function test_resumo_sem_login_e_com_filtro_fica_na_rede_e_no_recorte(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $filial = $this->criarEmpresaExtra($a['rede']->id, 'Filial');
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario']);
        $this->registrar(self::ONTEM.' 11:00', $filial, $a['usuario']);
        $this->registrar(self::ONTEM.' 12:00', $b['empresa'], $b['usuario']);

        $this->assertGuest();
        $this->assertSame(2, $this->resumo($a['rede'])->atividades);
        $this->assertSame(1, $this->resumo($b['rede']->id)->atividades);
        $this->assertSame(1, $this->resumo($a['rede'], new FiltrosAuditoria(unidade: $filial->id))->atividades);
    }

    public function test_resumo_chega_na_tela(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->registrar(self::ONTEM.' 10:00', $a['empresa'], $a['usuario']);

        $this->get(route('auditoria.index', ['dia' => self::ONTEM]))
            ->assertOk()
            ->assertViewHas('resumo', fn (ResumoDoPeriodo $r) => $r->porPessoa->sum('atividades') === 1)
            ->assertViewHas('totais', ['atividades' => 1, 'operacoes' => 1]);
    }

    /** A tela mostra as frases do Narrador; tentativa sem login nao e atribuida ao "Sistema". */
    public function test_a_tela_mostra_as_frases_narradas_e_a_tentativa_sem_autor(): void
    {
        $a = $this->criarRedeAutenticada();
        $a['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
        $this->registrar(self::ONTEM.' 10:00', $a['usuario'], null, 'acessos', DescricaoAtividade::SenhaIncorreta->value);
        $this->registrar(self::ONTEM.' 11:00', $a['usuario'], $a['usuario'], 'acessos', DescricaoAtividade::Saiu->value);

        $this->get(route('auditoria.index', ['dia' => self::ONTEM]))
            ->assertOk()
            ->assertViewHas('linhas', fn ($linhas) => $linhas->count() === 2)
            ->assertSeeInOrder(['11:00', 'Maria saiu do sistema', '10:00', 'Tentativa de entrada com senha incorreta na conta de Maria', 'Não identificado'])
            // O rotulo de quem fez (linha da tela) e "Nao identificado", nunca "Sistema".
            ->assertSee('data-tipo-ator="nao_identificado"', false)
            ->assertDontSee('data-tipo-ator="sistema"', false);
    }

    // ── Pontos de atencao: um teste por tipo ──────────────────────────────

    public function test_atividade_rotineira_nao_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $servico = ServicoFactory::new()->create(['rede_id' => $a['rede']->id, 'valor' => 50]);
        $agendamento = AgendamentoFactory::new()->create(['empresa_id' => $a['empresa']->id]);
        $this->ontemAs('10:00');

        ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $servico->update(['nome' => 'Corte renomeado']);
        $agendamento->update(['status' => StatusAgendamento::Confirmado]);
        $this->registrar(self::ONTEM.' 11:00', $a['usuario'], $a['usuario'], 'acessos', 'Entrou');

        $resumo = $this->resumo($a['rede']);

        $this->assertSame(4, $resumo->atividades);
        $this->assertSame(0, $resumo->totalPontos);
        $this->assertSame(0, array_sum($resumo->pontosPorTipo));
        $this->assertCount(0, $resumo->pontos);
    }

    public function test_exclusao_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $this->ontemAs('10:00');

        $cliente->delete();

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);
        $this->assertSame(1, $resumo->totalPontos);
        $this->assertSame([TipoPontoDeAtencao::Exclusao], $this->tiposDoPrimeiroPonto($resumo));
        $this->assertSame($cliente->id, $resumo->pontos->first()->atividade->subject_id);
    }

    public function test_cancelamento_e_ponto_de_atencao_no_masculino_e_no_feminino(): void
    {
        $a = $this->criarRedeAutenticada();
        $agendamento = AgendamentoFactory::new()->create(['empresa_id' => $a['empresa']->id]);
        $despesa = DespesaFactory::new()->create(['empresa_id' => $a['empresa']->id]);
        $this->ontemAs('10:00');

        $agendamento->update(['status' => StatusAgendamento::Cancelado]);
        $despesa->update(['status' => StatusDespesa::Cancelada]);

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(2, $resumo->pontosPorTipo[TipoPontoDeAtencao::Cancelamento->value]);
        $this->assertSame([TipoPontoDeAtencao::Cancelamento], $this->tiposDoPrimeiroPonto($resumo));
    }

    /** O estorno marca a baixa, cancela parcelas e estorna o titulo — tudo uma operacao so. */
    public function test_estorno_e_um_ponto_de_atencao_por_operacao(): void
    {
        $a = $this->criarRedeAutenticada();
        $pagamento = PagamentoFactory::new()->create(['empresa_id' => $a['empresa']->id, 'valor_total' => 200]);
        $paga = ParcelaPagamentoFactory::new()->paga()->create(['pagamento_id' => $pagamento->id, 'numero' => 1, 'total' => 2, 'valor' => 100]);
        ParcelaPagamentoFactory::new()->create(['pagamento_id' => $pagamento->id, 'numero' => 2, 'total' => 2, 'valor' => 100]);
        BaixaPagamentoFactory::new()->create(['parcela_pagamento_id' => $paga->id, 'valor' => 100]);
        $this->ontemAs('10:00');

        $this->numaOperacao(fn () => app(CaixaService::class)->estornarPagamento($pagamento->fresh()));

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(StatusPagamento::Estornado, $pagamento->fresh()->status);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::Estorno->value]);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::Cancelamento->value], 'a parcela pendente cancelada');
        $this->assertSame(1, $resumo->totalPontos);
        $this->assertCount(1, $resumo->pontos);
        $this->assertSame([TipoPontoDeAtencao::Cancelamento, TipoPontoDeAtencao::Estorno], $this->tiposDoPrimeiroPonto($resumo));
        // O titulo (ultimo a ser gravado na operacao) representa o estorno.
        $this->assertSame($pagamento->id, $resumo->pontos->first()->atividade->subject_id);
    }

    public function test_caixa_reaberto_e_ponto_de_atencao_e_fica_nas_alteracoes(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->ontemAs('08:00');
        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, self::ONTEM);
        $service->fechar($caixa, 100.00);

        $service->reabrir($caixa->fresh(), 'Erro de lancamento no fechamento');

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::CaixaReaberto->value]);
        $this->assertSame([TipoPontoDeAtencao::CaixaReaberto], $this->tiposDoPrimeiroPonto($resumo));
        $this->assertContains(
            'Caixa reaberto',
            $this->descricoes($this->doDia($a['rede'], new FiltrosAuditoria(categoria: CategoriaAuditoria::Alteracoes))),
        );
    }

    public function test_alteracao_de_valor_ou_preco_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $servico = ServicoFactory::new()->create(['rede_id' => $a['rede']->id, 'valor' => 50]);
        $produto = ProdutoFactory::new()->create(['rede_id' => $a['rede']->id, 'valor_venda' => 30]);
        $despesa = DespesaFactory::new()->create(['empresa_id' => $a['empresa']->id, 'valor_total' => 900]);
        $this->ontemAs('10:00');

        $servico->update(['valor' => 60]);
        $produto->update(['valor_venda' => 35]);
        $despesa->update(['valor_total' => 1000]);
        $servico->update(['nome' => 'Sem mudar o preco']);

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(3, $resumo->pontosPorTipo[TipoPontoDeAtencao::AlteracaoDeValor->value]);
        $this->assertSame(3, $resumo->totalPontos);
    }

    public function test_mudanca_de_perfil_ou_de_permissoes_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $perfis = app(PerfilAcessoService::class);
        $perfil = $perfis->criar($a['rede']->id, 'Caixa', ['cliente.ver']);
        $this->garantirRole('Recepcao', $a['rede']);
        $pessoa = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Profissional');
        $this->ontemAs('10:00');

        $perfis->atualizar($perfil, 'Caixa', ['cliente.ver', 'financeiro.ver']);
        app(UsuarioService::class)->atualizar($pessoa, new UsuarioData(nome: $pessoa->nome, email: $pessoa->email, papel: 'Recepcao'));
        $pessoa->fresh()->update(['nome' => 'Sem mudar o perfil']);

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(2, $resumo->pontosPorTipo[TipoPontoDeAtencao::PerfilOuPermissao->value]);
        $this->assertSame([TipoPontoDeAtencao::PerfilOuPermissao], $this->tiposDoPrimeiroPonto($resumo));
    }

    /** Contratar alguem e rotina: o perfil dado na criacao so chama atencao quando e o Admin. */
    public function test_criar_usuario_com_perfil_comum_nao_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->garantirRole('Recepcao', $a['rede']);
        $this->ontemAs('10:00');

        app(UsuarioService::class)->criar($a['rede'], new UsuarioData(
            nome: 'Nova Recepcionista', email: 'recepcao.nova@teste.com', password: 'senha-forte-123',
            papel: 'Recepcao', empresas: [$a['empresa']->id],
        ));

        $this->assertSame(0, $this->resumo($a['rede'])->pontosPorTipo[TipoPontoDeAtencao::PerfilOuPermissao->value]);
    }

    public function test_criar_outro_admin_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->ontemAs('10:00');

        app(UsuarioService::class)->criar($a['rede'], new UsuarioData(
            nome: 'Novo Socio', email: 'socio@teste.com', password: 'senha-forte-123', papel: PerfilAcesso::ADMIN,
        ));

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::PerfilOuPermissao->value]);
        $this->assertSame(DescricaoAtividade::AtribuiuPerfilAoUsuario->value, $resumo->pontos->first()->atividade->description);
    }

    /** O dono que se cadastra recebe o Admin sem ninguem logado: e o nascimento da rede, nao um alerta. */
    public function test_cadastro_de_uma_rede_nova_nao_e_ponto_de_atencao(): void
    {
        $this->garantirSeedsBase();
        auth()->logout();

        $this->post('/registrar', [
            'nome' => 'Dona Nova', 'email' => 'dona@nova.test', 'password' => 'senha-forte-123',
            'password_confirmation' => 'senha-forte-123', 'empresa' => 'Estudio Novo',
        ])->assertRedirect(route('verificacao.aviso'));

        $dona = Usuario::withoutGlobalScopes()->where('email', 'dona@nova.test')->sole();
        $resumo = $this->resumo((int) $dona->rede_id, dia: '2026-11-19');
        $this->assertGreaterThan(0, $resumo->atividades);
        $this->assertSame(0, $resumo->pontosPorTipo[TipoPontoDeAtencao::PerfilOuPermissao->value]);
        $this->assertSame(0, $resumo->totalPontos);

        // O cadastro se identifica na linha (marca explicita), nao pela falta de quem fez.
        $atribuiu = Atividade::withoutGlobalScopes()->where('subject_id', $dona->id)
            ->where('description', DescricaoAtividade::AtribuiuPerfilAoUsuario->value)->sole();
        $this->assertSame(DescricaoAtividade::ORIGEM_CADASTRO_DA_REDE, $atribuiu->properties['origem']);
    }

    /** Admin criado sem ninguem logado FORA do cadastro (comando, job) continua chamando atencao. */
    public function test_admin_criado_sem_ninguem_logado_fora_do_cadastro_e_ponto_de_atencao(): void
    {
        $a = $this->criarRede('a');
        $this->ontemAs('10:00');

        app(CriarUsuarioAction::class)->executar($a['rede'], new UsuarioData(
            nome: 'Admin pelo console', email: 'console@teste.com', password: 'senha-forte-123', papel: PerfilAcesso::ADMIN,
        ));

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::PerfilOuPermissao->value]);
        $this->assertArrayNotHasKey('origem', $resumo->pontos->first()->atividade->properties->all());
    }

    public function test_dois_fatores_desligado_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $doisFatores = app(DoisFatoresService::class);
        $this->ontemAs('10:00');

        $doisFatores->desativar($a['usuario']);
        $doisFatores->definirExigencia($a['rede'], true);
        $doisFatores->definirExigencia($a['rede']->fresh(), false);

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(2, $resumo->pontosPorTipo[TipoPontoDeAtencao::DoisFatoresDesligado->value], 'desativar e deixar de exigir; passar a exigir nao');
    }

    public function test_confirmacao_que_deixa_de_pedir_o_codigo_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $a['rede']->forceFill([
            'confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo',
            'confirmacao_exportacoes' => true, 'confirmacao_contas_admin' => false, 'confirmacao_usuarios' => true,
        ])->save();
        $this->ontemAs('10:00');
        $item = app(ConfirmacaoDaRede::class);

        $item->definirAjuste($a['rede'], ConfirmacaoDaRede::MINUTOS, '30');                          // nao
        $item->definirAjuste($a['rede'], ConfirmacaoDaRede::PARTES, ['exportacoes']);                 // Usuarios sem o codigo
        $item->definirAjuste($a['rede'], ConfirmacaoDaRede::PARTES, ['exportacoes', 'perfis']);       // nao
        $item->definirAjuste($a['rede'], ConfirmacaoDaRede::METODO, 'senha_ou_codigo');               // a senha volta a valer
        $item->definirAjuste($a['rede'], ConfirmacaoDaRede::PARTES, ['exportacoes']);                 // nao: ja aceitava a senha

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(2, $resumo->pontosPorTipo[TipoPontoDeAtencao::DoisFatoresDesligado->value] ?? 0,
            'so o que deixa de pedir o codigo do app conta');
    }

    public function test_dois_fatores_redefinido_pelo_administrador_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $pessoa = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->ativarDoisFatores($pessoa);
        $this->ontemAs('10:00');

        app(DoisFatoresService::class)->redefinir($pessoa->fresh());

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::DoisFatoresDesligado->value]);
        $this->assertSame(DescricaoAtividade::DoisFatoresRedefinidoPeloAdministrador->value, $resumo->pontos->first()->atividade->description);
    }

    public function test_dois_fatores_redefinido_pelo_suporte_e_ponto_de_atencao(): void
    {
        $a = $this->criarRede('a');
        $this->ativarDoisFatores($a['usuario']);
        $this->ontemAs('10:00');

        app(DoisFatoresService::class)->redefinirPeloSuporte($a['usuario']->fresh(), 'Perdeu o aparelho', 'operador');

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::DoisFatoresDesligado->value]);
        $this->assertSame(DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte->value, $resumo->pontos->first()->atividade->description);
    }

    public function test_senha_de_outra_pessoa_redefinida_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $pessoa = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->ontemAs('10:00');

        $this->put(route('usuarios.update', $pessoa), [
            'nome' => $pessoa->nome,
            'email' => $pessoa->email,
            'password' => 'senha-dada-pelo-admin-55',
            'password_confirmation' => 'senha-dada-pelo-admin-55',
            'papel' => 'Recepcao',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect();

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::SenhaDeOutraPessoa->value]);
        $this->assertSame([TipoPontoDeAtencao::SenhaDeOutraPessoa], $this->tiposDoPrimeiroPonto($resumo));
    }

    public function test_alterar_a_propria_senha_nao_e_ponto_de_atencao(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->ontemAs('10:00');

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'nova-senha-perfil-91',
            'password_confirmation' => 'nova-senha-perfil-91',
        ])->assertRedirect();

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->atividades);
        $this->assertSame(0, $resumo->totalPontos);
    }

    public function test_tentativa_de_entrada_falha_e_ponto_de_atencao(): void
    {
        $a = $this->criarRede('a');
        $inativo = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $inativo->update(['ativo' => false]);
        $comDoisFatores = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');
        $this->ativarDoisFatores($comDoisFatores);
        $this->ontemAs('10:00');

        $this->post(route('login'), ['email' => $a['usuario']->email, 'password' => 'senha-errada']);
        $this->post(route('login'), ['email' => $inativo->email, 'password' => 'password']);
        $this->post(route('login'), ['email' => $comDoisFatores->email, 'password' => 'password']);
        $this->post('/login/dois-fatores', ['codigo' => '000000']);
        $this->post(route('login'), ['email' => $a['usuario']->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($a['usuario']);

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(3, $resumo->pontosPorTipo[TipoPontoDeAtencao::EntradaFalha->value], 'a entrada que deu certo nao conta');
        $this->assertSame([TipoPontoDeAtencao::EntradaFalha], $this->tiposDoPrimeiroPonto($resumo));
    }

    // ── Pontos de atencao: lista curta e operacoes ────────────────────────

    public function test_operacao_com_pontos_de_tipos_diferentes_vira_um_item_so(): void
    {
        $a = $this->criarRedeAutenticada();
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $servico = ServicoFactory::new()->create(['rede_id' => $a['rede']->id, 'valor' => 50]);
        $this->ontemAs('10:00');

        $this->numaOperacao(function () use ($cliente, $servico): void {
            $cliente->delete();
            $servico->update(['valor' => 70]);
        });

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(1, $resumo->totalPontos);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);
        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::AlteracaoDeValor->value]);
        $this->assertCount(1, $resumo->pontos);
        $this->assertSame([TipoPontoDeAtencao::Exclusao, TipoPontoDeAtencao::AlteracaoDeValor], $this->tiposDoPrimeiroPonto($resumo));
    }

    public function test_lista_de_pontos_e_curta_mas_a_contagem_e_completa(): void
    {
        $a = $this->criarRedeAutenticada();
        $clientes = ClienteFactory::new()->count(12)->create(['rede_id' => $a['rede']->id]);

        foreach ($clientes->values() as $i => $cliente) {
            $this->ontemAs(sprintf('10:%02d', $i));
            $cliente->delete();
        }

        $resumo = $this->resumo($a['rede']);
        $this->assertSame(12, $resumo->pontosPorTipo[TipoPontoDeAtencao::Exclusao->value]);
        $this->assertSame(12, $resumo->totalPontos);
        $this->assertCount(AuditoriaService::LIMITE_PONTOS, $resumo->pontos);
        $this->assertSame($clientes->last()->id, $resumo->pontos->first()->atividade->subject_id, 'mais recentes primeiro');
        $this->assertContainsOnlyInstancesOf(PontoDeAtencao::class, $resumo->pontos);
    }

    public function test_pontos_de_atencao_ficam_na_rede_e_no_dia(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $clienteA = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $clienteB = ClienteFactory::new()->create(['rede_id' => $b['rede']->id]);
        $outroDia = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $this->ontemAs('10:00');
        $clienteA->delete();
        $clienteB->delete();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 23:59', self::SP)->utc());
        $outroDia->delete();

        $this->assertSame(1, $this->resumo($a['rede'])->totalPontos);
        $this->assertSame($clienteA->id, $this->resumo($a['rede'])->pontos->first()->atividade->subject_id);
        $this->assertSame(1, $this->resumo($b['rede'])->totalPontos);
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
        $this->travelTo(CarbonImmutable::parse('2026-11-19 22:00:00', self::SP)->utc());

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
