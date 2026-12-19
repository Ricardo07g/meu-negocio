<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\ResumoDoPeriodo;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Requests\RecorteAuditoriaRequest;
use App\Modules\Auditoria\Support\PeriodoAuditoria;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\{BaixaPagamentoFactory, ClienteFactory, DespesaFactory, PagamentoFactory, ParcelaPagamentoFactory, ServicoFactory};
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A tela da auditoria, como o dono da rede a usa: o periodo (um dia ou um intervalo de ate 31),
 * a barra com atalhos, setas e filtros, a coluna Resumo (pontos de atencao e pessoas), a linha
 * do tempo narrada com o detalhe de cada acao, a paginacao pelo cursor e o bloco JSON que o JS
 * emenda — sempre com os filtros junto e so a rede de quem consulta.
 */
class TelaAuditoriaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** Dias consultados: as fixtures (rede, empresa, usuarios) nascem "hoje" e nao entram neles. */
    private const ANTEONTEM = '2026-11-17';

    private const ONTEM = '2026-11-18';

    /** Quinta-feira: a semana comecou na segunda, 16/11. */
    private const HOJE = '2026-11-19';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        // Relogio sempre em UTC, como o app roda: num fuso diferente, o Carbon passaria a ler
        // as datas do banco nesse fuso (so no teste).
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());
        $this->a = $this->criarRedeAutenticada();
        $this->a['usuario']->forceFill(['nome' => 'Maria Souza'])->saveQuietly();
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    private function ontemAs(string $hora): void
    {
        $this->travelTo(CarbonImmutable::parse(self::ONTEM.' '.$hora, self::SP)->utc());
    }

    private function pessoa(string $nome, ?Rede $rede = null, ?Empresa $empresa = null): Usuario
    {
        $pessoa = $this->criarUsuarioComum($rede ?? $this->a['rede'], $empresa ?? $this->a['empresa'], 'Recepcao');
        $pessoa->forceFill(['nome' => $nome])->saveQuietly();

        return $pessoa->fresh();
    }

    /** Usuario da rede com um perfil que tem TODAS as permissoes, mas nao e o Admin. */
    private function gerente(): Usuario
    {
        $gerente = $this->pessoa('Gerente Geral');
        $this->garantirRole('Recepcao', $this->a['rede'])->syncPermissions(PerfilAcesso::admin()->permissions);

        return $gerente->fresh();
    }

    /** Uma linha na trilha num momento de Sao Paulo (gravado em UTC, como o app grava). */
    private function registrar(string $momentoSp, Model $sujeito, ?Usuario $causer, string $descricao, string $log = 'alteracoes'): Atividade
    {
        $logger = activity($log)
            ->performedOn($sujeito)
            ->createdAt(CarbonImmutable::parse($momentoSp, self::SP)->utc());

        $causer !== null ? $logger->causedBy($causer) : $logger->causedByAnonymous();

        return $logger->log($descricao);
    }

    private function numaOperacao(callable $acao): void
    {
        LogBatch::startBatch();

        try {
            $acao();
        } finally {
            LogBatch::endBatch();
        }
    }

    /** Ontem as 11h, a pessoa logada exclui um cliente (ponto de atencao: Exclusao). */
    private function exclusaoOntem(?Usuario $quem = null, string $cliente = 'Ana'): void
    {
        $registro = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => $cliente]);
        $this->ontemAs('11:00');
        $this->actingAs($quem ?? $this->a['usuario']);
        $registro->delete();
        $this->actingAs($this->a['usuario']);
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());
    }

    /** URL da tela crua (o que o usuario digita ou um link antigo traz). */
    private function tela(array $parametros = []): string
    {
        return route('auditoria.index', $parametros);
    }

    /** URL da tela no formato que ela mesma monta: o periodo primeiro, depois os filtros na ordem do form. */
    private function periodo(string $de, string $ate, array $filtros = []): string
    {
        return route('auditoria.index', ['de' => $de, 'ate' => $ate, ...$filtros]);
    }

    /** A tag que tem `$marca` tambem tem `$atributo` (a ordem dos atributos nao importa). */
    private function assertNaMesmaTag(TestResponse $resposta, string $marca, string $atributo): void
    {
        $this->assertTrue(
            $this->naMesmaTag((string) $resposta->getContent(), $marca, $atributo),
            "Nenhuma tag com [{$marca}] tem [{$atributo}].",
        );
    }

    private function assertNaoNaMesmaTag(TestResponse $resposta, string $marca, string $atributo): void
    {
        $this->assertFalse(
            $this->naMesmaTag((string) $resposta->getContent(), $marca, $atributo),
            "Uma tag com [{$marca}] tem [{$atributo}].",
        );
    }

    private function naMesmaTag(string $html, string $marca, string $atributo): bool
    {
        $m = preg_quote($marca, '/');
        $a = preg_quote($atributo, '/');

        return preg_match("/<[^<>]*{$m}[^<>]*{$a}[^<>]*>|<[^<>]*{$a}[^<>]*{$m}[^<>]*>/", $html) === 1;
    }

    private function href(string $url): string
    {
        return 'href="'.e($url).'"';
    }

    /** O miolo do form da planilha (o do Exportar), para conferir os campos ocultos dele. */
    private function formDaPlanilha(string $html): string
    {
        $acao = preg_quote('action="'.e(route('auditoria.exportar')).'"', '/');
        $this->assertSame(1, preg_match("/<form[^>]*{$acao}[^>]*>(.*?)<\/form>/s", $html, $form), 'form da planilha nao encontrado');

        return $form[1];
    }

    // ── Menu ──────────────────────────────────────────────────────────────

    public function test_menu_mostra_a_auditoria_para_o_admin(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->tela())
            ->assertSee('Auditoria');
    }

    public function test_menu_nao_mostra_a_auditoria_para_quem_nao_e_admin(): void
    {
        $this->actingAs($this->gerente());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee($this->tela());
    }

    // ── O periodo na barra ────────────────────────────────────────────────

    public function test_um_dia_mostra_o_rotulo_e_a_data(): void
    {
        $this->get($this->tela())
            ->assertOk()
            ->assertSee('data-auditoria', false)
            ->assertSee('data-periodo-rotulo>Hoje · quinta-feira<', false)
            ->assertSee('data-periodo-datas>19/11/2026<', false);

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-periodo-rotulo>Ontem · quarta-feira<', false)
            ->assertSee('data-periodo-datas>18/11/2026<', false);
    }

    public function test_periodo_de_varios_dias_mostra_o_rotulo_e_as_datas(): void
    {
        $this->get($this->periodo('2026-11-16', self::HOJE))
            ->assertOk()
            ->assertSee('data-periodo-rotulo>Esta semana<', false)
            ->assertSee('data-periodo-datas>16/11 a 19/11/2026 · 4 dias<', false);

        $this->get($this->periodo('2026-11-10', '2026-11-12'))
            ->assertOk()
            ->assertSee('data-periodo-rotulo>Período<', false)
            ->assertSee('data-periodo-datas>10/11 a 12/11/2026 · 3 dias<', false);
    }

    public function test_atalhos_sao_links_que_levam_os_filtros_e_marcam_o_atual(): void
    {
        $filtros = ['categoria' => 'acessos'];

        $resposta = $this->get($this->tela($filtros))->assertOk();

        foreach ([
            'hoje' => [self::HOJE, self::HOJE],
            'ontem' => [self::ONTEM, self::ONTEM],
            'semana' => ['2026-11-16', self::HOJE],
            'semana_passada' => ['2026-11-09', '2026-11-15'],
            '7_dias' => ['2026-11-13', self::HOJE],
            'mes' => ['2026-11-01', self::HOJE],
            'mes_passado' => ['2026-10-01', '2026-10-31'],
            '30_dias' => ['2026-10-21', self::HOJE],
        ] as $chave => [$de, $ate]) {
            $this->assertNaMesmaTag($resposta, "data-atalho=\"{$chave}\"", $this->href($this->periodo($de, $ate, $filtros)));
            $resposta->assertSee(PeriodoAuditoria::rotuloDoAtalho($chave));
        }

        $this->assertNaMesmaTag($resposta, 'data-atalho="hoje"', 'aria-current="true"');
        $this->assertNaoNaMesmaTag($resposta, 'data-atalho="ontem"', 'aria-current');
    }

    public function test_setas_andam_um_periodo_mantendo_os_filtros(): void
    {
        $filtros = ['categoria' => 'acessos', 'modulo' => 'usuarios'];

        $dia = $this->get($this->tela(['dia' => self::ONTEM, ...$filtros]))->assertOk();
        $this->assertNaMesmaTag($dia, 'data-periodo="anterior"', $this->href($this->periodo(self::ANTEONTEM, self::ANTEONTEM, $filtros)));
        $this->assertNaMesmaTag($dia, 'data-periodo="proximo"', $this->href($this->periodo(self::HOJE, self::HOJE, $filtros)));

        // "Esta semana" (parcial) volta para a semana passada INTEIRA.
        $semana = $this->get($this->periodo('2026-11-16', self::HOJE, $filtros))->assertOk();
        $this->assertNaMesmaTag($semana, 'data-periodo="anterior"', $this->href($this->periodo('2026-11-09', '2026-11-15', $filtros)));

        // Um mes inteiro anda de mes em mes; o proximo para em hoje.
        $mes = $this->get($this->periodo('2026-10-01', '2026-10-31'))->assertOk();
        $this->assertNaMesmaTag($mes, 'data-periodo="anterior"', $this->href($this->periodo('2026-09-01', '2026-09-30')));
        $this->assertNaMesmaTag($mes, 'data-periodo="proximo"', $this->href($this->periodo('2026-11-01', self::HOJE)));
    }

    public function test_proximo_fica_desabilitado_quando_o_periodo_chega_em_hoje(): void
    {
        foreach ([$this->tela(), $this->periodo('2026-11-16', self::HOJE)] as $url) {
            $resposta = $this->get($url)->assertOk()->assertDontSee('2026-11-20');

            $this->assertNaMesmaTag($resposta, 'data-periodo="proximo"', 'disabled');
            $this->assertNaMesmaTag($resposta, 'data-periodo="proximo"', 'title="Hoje ainda está em andamento"');
            $this->assertNaoNaMesmaTag($resposta, 'data-periodo="proximo"', 'href=');
        }

        $this->assertNaoNaMesmaTag($this->get($this->tela(['dia' => self::ONTEM])), 'data-periodo="proximo"', 'disabled');
    }

    public function test_intervalo_livre_leva_os_filtros_e_os_limites_das_datas(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertOk()
            ->assertSeeInOrder([
                'data-periodo-personalizado',
                'name="categoria" value="acessos"',
                'name="de" value="2026-11-18"',
                'name="ate" value="2026-11-18"',
                'Ver',
            ], false)
            // Hoje e o teto; o piso e so uma dica da retencao (365 dias contando hoje).
            ->assertSee('max="2026-11-19"', false)
            ->assertSee('min="2025-11-20"', false)
            ->assertSee('Na tela cabem até 31 dias');
    }

    // ── Barra: filtros, limpar e exportar ─────────────────────────────────

    public function test_filtros_da_barra_levam_o_periodo_e_o_ponto_em_campos_ocultos(): void
    {
        $this->get($this->periodo(self::ANTEONTEM, self::ONTEM, ['categoria' => 'acessos', 'ponto' => 'exclusao']))
            ->assertOk()
            ->assertSeeInOrder([
                'data-filtros',
                'name="de" value="2026-11-17"',
                'name="ate" value="2026-11-18"',
                'name="ponto" value="exclusao"',
                'id="filtro-pessoa"',
                'id="filtro-categoria"',
                'id="filtro-modulo"',
            ], false)
            ->assertSee('data-submeter-ao-mudar', false);
    }

    public function test_unidade_so_aparece_com_mais_de_uma_unidade(): void
    {
        $this->get($this->tela())->assertOk()->assertDontSee('id="filtro-unidade"', false);

        $this->criarEmpresaExtra($this->a['rede']->id, 'Filial Norte');

        $this->get($this->tela())
            ->assertOk()
            ->assertSee('id="filtro-unidade"', false)
            ->assertSee('Filial Norte');
    }

    public function test_sem_filtro_nao_ha_etiquetas_nem_limpar(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertDontSee('data-tirar-filtro', false)
            ->assertDontSee('data-limpar-filtros', false);

        $comFiltro = $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']))->assertOk();
        $this->assertNaMesmaTag($comFiltro, 'data-limpar-filtros', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
    }

    public function test_exportar_vem_com_o_periodo_e_os_filtros_e_o_pdf_so_num_dia(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertOk()
            ->assertSee(route('auditoria.exportar'))
            ->assertSeeInOrder(['id="exportar-de"', 'value="2026-11-18"', 'id="exportar-ate"', 'value="2026-11-18"'], false)
            ->assertSee(route('auditoria.pdf', ['de' => self::ONTEM, 'ate' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertSee('PDF do dia')
            ->assertDontSee('O PDF é de um dia só');

        $this->get($this->periodo(self::ANTEONTEM, self::ONTEM, ['categoria' => 'acessos']))
            ->assertOk()
            ->assertSeeInOrder(['id="exportar-de"', 'value="2026-11-17"', 'id="exportar-ate"', 'value="2026-11-18"'], false)
            ->assertDontSee(route('auditoria.pdf'))
            ->assertSee('O PDF é de um dia só — escolha um dia para gerá-lo.');
    }

    /** Os filtros da coluna (um tipo de ponto, ou "so eles") tambem recortam a planilha. */
    public function test_planilha_leva_o_ponto_e_o_so_eles_em_campos_ocultos(): void
    {
        $comPonto = $this->formDaPlanilha((string) $this->get($this->periodo(self::ANTEONTEM, self::ONTEM, ['ponto' => 'exclusao']))->assertOk()->getContent());
        $this->assertStringContainsString('<input type="hidden" name="ponto" value="exclusao">', $comPonto);
        $this->assertStringNotContainsString('name="atencao"', $comPonto);

        $soEles = $this->formDaPlanilha((string) $this->get($this->periodo(self::ANTEONTEM, self::ONTEM, ['atencao' => 1]))->assertOk()->getContent());
        $this->assertStringContainsString('<input type="hidden" name="atencao" value="1">', $soEles);
        $this->assertStringNotContainsString('name="ponto"', $soEles);

        $semFiltro = $this->formDaPlanilha((string) $this->get($this->periodo(self::ANTEONTEM, self::ONTEM))->assertOk()->getContent());
        $this->assertStringNotContainsString('type="hidden"', $semFiltro);
    }

    // ── A linha do tempo ──────────────────────────────────────────────────

    public function test_admin_ve_as_frases_os_pontos_e_as_pessoas_do_dia(): void
    {
        $joao = $this->pessoa('João Lima');
        $despesa = DespesaFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'nome' => 'Aluguel', 'valor_total' => 2000]);

        $this->ontemAs('09:15');
        ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $this->ontemAs('10:40');
        $this->actingAs($joao);
        $despesa->delete();
        $this->actingAs($this->a['usuario']);

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-totais>2 ações · 2 registros · mais recentes primeiro · horário de Brasília<', false)
            ->assertSeeInOrder(['Pontos de atenção', 'Exclusão', 'Pessoas do dia', 'João Lima', 'Maria Souza'])
            ->assertSeeInOrder([
                'Linha do tempo',
                '10:40', "João Lima excluiu a despesa 'Aluguel' (R$ 2.000,00)",
                '09:15', "Maria Souza cadastrou o cliente 'Ana'",
            ]);
    }

    public function test_um_dia_agrupa_a_linha_do_tempo_por_hora(): void
    {
        $this->registrar(self::ONTEM.' 10:40', $this->a['empresa'], $this->a['usuario'], 'Mais tarde');
        $this->registrar(self::ONTEM.' 10:05', $this->a['empresa'], $this->a['usuario'], 'Na mesma hora');
        $this->registrar(self::ONTEM.' 09:15', $this->a['empresa'], $this->a['usuario'], 'Mais cedo');

        $resposta = $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSeeInOrder([
                'data-lista-auditoria',
                'data-grupo="2026-11-18T10"', '10h', 'Mais tarde', 'Na mesma hora',
                'data-grupo="2026-11-18T09"', '09h', 'Mais cedo',
            ], false);

        $this->assertSame(2, substr_count((string) $resposta->getContent(), 'data-grupo='));
    }

    public function test_periodo_de_varios_dias_agrupa_por_dia_e_mostra_a_data_nas_linhas(): void
    {
        $this->registrar(self::ANTEONTEM.' 08:00', $this->a['empresa'], $this->a['usuario'], 'Feito anteontem');
        $this->registrar(self::HOJE.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Feito hoje cedo');

        $this->get($this->periodo(self::ANTEONTEM, self::HOJE))
            ->assertOk()
            ->assertSeeInOrder([
                'data-grupo="2026-11-19"', 'quinta-feira, 19/11/2026 · hoje', 'Feito hoje cedo',
                'data-grupo="2026-11-17"', 'terça-feira, 17/11/2026', '17/11', 'Feito anteontem',
            ], false)
            ->assertDontSee('data-grupo="2026-11-18"', false)
            ->assertSee('Pessoas no período');
    }

    /**
     * O grupo e o DIA LOCAL (Brasilia): 23h30 do ultimo dia do periodo ja e 02h30 UTC do dia
     * seguinte e continua no grupo do seu dia — nem some do periodo nem vira um grupo novo.
     */
    public function test_acao_tarde_da_noite_fica_no_grupo_do_dia_local(): void
    {
        $this->registrar(self::ONTEM.' 23:30', $this->a['empresa'], $this->a['usuario'], 'Feito as 23h30 do dia 18');
        $this->registrar(self::ANTEONTEM.' 22:00', $this->a['empresa'], $this->a['usuario'], 'Feito as 22h do dia 17');

        $this->get($this->periodo(self::ANTEONTEM, self::ONTEM))
            ->assertOk()
            ->assertSeeInOrder([
                'data-grupo="2026-11-18"', 'quarta-feira, 18/11/2026', '23:30', 'Feito as 23h30 do dia 18',
                'data-grupo="2026-11-17"', 'terça-feira, 17/11/2026', '22:00', 'Feito as 22h do dia 17',
            ], false)
            ->assertDontSee('data-grupo="2026-11-19"', false);
    }

    public function test_cabecalho_da_linha_do_tempo_conta_acoes_e_registros_com_os_filtros(): void
    {
        $this->numaOperacao(function (): void {
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Parte A');
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Parte B');
        });
        $this->registrar(self::ONTEM.' 11:00', $this->a['empresa'], $this->a['usuario'], 'Avulsa');
        $this->registrar(self::ONTEM.' 12:00', $this->a['usuario'], $this->a['usuario'], 'Entrou', 'acessos');

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-totais>3 ações · 4 registros ·', false);

        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertOk()
            ->assertSee('data-totais>1 ação · 1 registro ·', false);
    }

    public function test_dia_sem_movimento_mostra_um_estado_vazio_amigavel(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Nenhuma movimentação neste dia')
            ->assertSee('Ver o dia anterior')
            ->assertSee('data-totais>0 ações · 0 registros ·', false)
            ->assertDontSee('data-carregar-mais', false)
            ->assertDontSee('data-lista-auditoria', false);

        $this->get($this->periodo(self::ANTEONTEM, self::ONTEM))
            ->assertOk()
            ->assertSee('Nenhuma movimentação neste período')
            ->assertSee('Ver o período anterior');
    }

    public function test_filtro_sem_resultado_oferece_limpar_os_filtros(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Alteracao do dia');

        $resposta = $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'exportacoes']))
            ->assertOk()
            ->assertDontSee('Alteracao do dia')
            ->assertSee('Nenhuma ação com esses filtros');

        $this->assertNaMesmaTag($resposta, 'data-limpar-vazio', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
    }

    // ── Etiquetas dos filtros ativos ──────────────────────────────────────

    public function test_etiquetas_dos_filtros_ativos_tiram_so_aquele_filtro(): void
    {
        $joao = $this->pessoa('João Lima');
        $filtros = ['pessoa' => $joao->id, 'categoria' => 'alteracoes', 'ponto' => 'exclusao'];

        $resposta = $this->get($this->periodo(self::ONTEM, self::ONTEM, $filtros))
            ->assertOk()
            ->assertSeeInOrder([
                'data-tirar-filtro="pessoa"', 'João Lima',
                'data-tirar-filtro="categoria"', 'Alterações',
                'data-tirar-filtro="ponto"', 'Exclusão',
            ], false)
            ->assertDontSee('data-tirar-filtro="modulo"', false);

        $this->assertNaMesmaTag($resposta, 'data-tirar-filtro="pessoa"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['categoria' => 'alteracoes', 'ponto' => 'exclusao'])));
        $this->assertNaMesmaTag($resposta, 'data-tirar-filtro="categoria"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['pessoa' => $joao->id, 'ponto' => 'exclusao'])));
        $this->assertNaMesmaTag($resposta, 'data-tirar-filtro="ponto"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['pessoa' => $joao->id, 'categoria' => 'alteracoes'])));

        $atencao = $this->get($this->periodo(self::ONTEM, self::ONTEM, ['atencao' => 1]))
            ->assertOk()
            ->assertSee('Só pontos de atenção');
        $this->assertNaMesmaTag($atencao, 'data-tirar-filtro="atencao"', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
    }

    // ── Coluna Resumo: pontos de atencao ──────────────────────────────────

    /**
     * Uma linha por tipo, com a contagem e o link do filtro. Um estorno conta como estorno E
     * como cancelamento (a parcela pendente): o total do selo e o numero real de acoes.
     */
    public function test_coluna_mostra_um_tipo_de_ponto_por_linha_com_a_contagem_e_o_link(): void
    {
        $pagamento = PagamentoFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'valor_total' => 200]);
        $paga = ParcelaPagamentoFactory::new()->paga()->create(['pagamento_id' => $pagamento->id, 'numero' => 1, 'total' => 2, 'valor' => 100]);
        ParcelaPagamentoFactory::new()->create(['pagamento_id' => $pagamento->id, 'numero' => 2, 'total' => 2, 'valor' => 100]);
        BaixaPagamentoFactory::new()->create(['parcela_pagamento_id' => $paga->id, 'valor' => 100]);
        $this->ontemAs('10:00');
        $this->numaOperacao(fn () => app(CaixaService::class)->estornarPagamento($pagamento->fresh()));
        $this->exclusaoOntem();

        $resposta = $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-total-pontos>2<', false)
            ->assertSeeInOrder([
                'Pontos de atenção',
                'Graves',
                'data-ponto="exclusao"', 'feather-trash-2', 'Exclusão', 'aud-tile-n">1<',
                'Para conferir',
                'data-ponto="cancelamento"', 'Cancelamento', 'aud-tile-n">1<',
                'data-ponto="estorno"', 'Estorno', 'aud-tile-n">1<',
            ], false)
            ->assertDontSee('data-ponto="caixa_reaberto"', false)
            ->assertDontSee('data-ponto="acao_negada"', false);

        $this->assertNaMesmaTag($resposta, 'data-ponto="estorno"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['ponto' => 'estorno'])));
        $this->assertNaoNaMesmaTag($resposta, 'data-ponto="estorno"', 'aria-current');
        // O botao "Resumo" do celular leva o mesmo total.
        $resposta->assertSee('data-resumo-pontos>2<', false);
    }

    public function test_clicar_num_ponto_filtra_a_linha_do_tempo_e_clicar_de_novo_desliga(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Rotina do dia');
        $this->exclusaoOntem();

        $resposta = $this->get($this->periodo(self::ONTEM, self::ONTEM, ['ponto' => 'exclusao']))
            ->assertOk()
            ->assertSee("Maria Souza excluiu o cliente 'Ana'")
            ->assertDontSee('Rotina do dia');

        $this->assertNaMesmaTag($resposta, 'data-ponto="exclusao"', 'aria-current="true"');
        $this->assertNaMesmaTag($resposta, 'data-ponto="exclusao"', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
        // Escolher "so eles" troca o tipo pelo filtro de atencao (e vice-versa).
        $this->assertNaMesmaTag($resposta, 'data-so-atencao', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['atencao' => 1])));
    }

    public function test_so_eles_liga_e_desliga_o_filtro_de_atencao(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Rotina do dia');
        $this->exclusaoOntem();

        $sem = $this->get($this->tela(['dia' => self::ONTEM]))->assertOk()->assertSee('Rotina do dia')->assertSee('só eles');
        $this->assertNaMesmaTag($sem, 'data-so-atencao', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['atencao' => 1])));
        $this->assertNaoNaMesmaTag($sem, 'data-so-atencao', 'aria-current');

        $com = $this->get($this->periodo(self::ONTEM, self::ONTEM, ['atencao' => 1]))
            ->assertOk()
            ->assertSee("Maria Souza excluiu o cliente 'Ana'")
            ->assertDontSee('Rotina do dia');

        $this->assertNaMesmaTag($com, 'data-so-atencao', 'aria-current="true"');
        $this->assertNaMesmaTag($com, 'data-so-atencao', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
        $this->assertNaMesmaTag($com, 'data-ponto="exclusao"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['ponto' => 'exclusao'])));
    }

    public function test_sem_pontos_a_coluna_diz_que_esta_tudo_certo(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Rotina do dia');

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Nenhum ponto de atenção neste dia.')
            ->assertDontSee('data-total-pontos', false)
            ->assertDontSee('data-so-atencao', false)
            ->assertDontSee('data-ponto=', false);

        $this->get($this->periodo(self::ANTEONTEM, self::ONTEM))
            ->assertOk()
            ->assertSee('Nenhum ponto de atenção neste período.');
    }

    // ── Coluna Resumo: pessoas ────────────────────────────────────────────

    public function test_pessoas_do_dia_com_contagem_e_link_que_mantem_o_periodo_e_os_filtros(): void
    {
        $joao = $this->pessoa('João Lima');
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $joao, 'Primeira do João');
        $this->exclusaoOntem($joao);
        $this->registrar(self::ONTEM.' 12:00', $this->a['empresa'], $this->a['usuario'], 'Feita pela Maria');

        $resposta = $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'alteracoes']))
            ->assertOk()
            ->assertSee('Pessoas do dia')
            ->assertSee('data-total-pessoas>2<', false)
            ->assertSeeInOrder([
                'data-pessoa-todas', 'Todas as pessoas', '3 ações',
                'data-pessoa-nome="João Lima"', '2 ações', '1 de atenção',
                'data-pessoa-nome="Maria Souza"', '1 ação',
            ], false)
            ->assertSee('data-busca-pessoa', false)
            ->assertSee('Ninguém com esse nome neste dia.');

        $this->assertNaMesmaTag($resposta, 'data-pessoa-nome="João Lima"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['pessoa' => $joao->id, 'categoria' => 'alteracoes'])));
        $this->assertNaMesmaTag($resposta, 'data-pessoa-todas', 'aria-current="true"');
        $this->assertNaMesmaTag($resposta, 'data-busca-vazia', 'hidden');
    }

    /** A coluna usa o escopo (periodo + unidade): filtrar uma pessoa nao some com as outras. */
    public function test_filtrar_uma_pessoa_nao_some_com_as_outras_da_coluna(): void
    {
        $joao = $this->pessoa('João Lima');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $joao, 'Feito pelo João');
        $this->registrar(self::ONTEM.' 11:00', $this->a['empresa'], $this->a['usuario'], 'Feito pela Maria');

        $resposta = $this->get($this->periodo(self::ONTEM, self::ONTEM, ['pessoa' => $joao->id, 'categoria' => 'alteracoes']))
            ->assertOk()
            ->assertSee('Feito pelo João')
            ->assertDontSee('Feito pela Maria')
            ->assertSee('data-pessoa-nome="Maria Souza"', false)
            ->assertSee('data-total-pessoas>2<', false);

        $this->assertNaMesmaTag($resposta, 'data-pessoa-nome="João Lima"', 'aria-current="true"');
        // Clicar de novo na pessoa (ou em "Todas") volta a todas sem perder o periodo e a categoria.
        $this->assertNaMesmaTag($resposta, 'data-pessoa-nome="João Lima"', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['categoria' => 'alteracoes'])));
        $this->assertNaMesmaTag($resposta, 'data-pessoa-todas', $this->href($this->periodo(self::ONTEM, self::ONTEM, ['categoria' => 'alteracoes'])));
        $this->assertNaoNaMesmaTag($resposta, 'data-pessoa-todas', 'aria-current');
    }

    /**
     * Filtrar alguem que nao agiu logado no escopo (so houve tentativas de entrar na conta dela):
     * a linha dela aparece na coluna, marcada, com 0 acoes — senao nada ficaria marcado.
     */
    public function test_pessoa_filtrada_sem_acao_aparece_marcada_na_coluna(): void
    {
        $joana = $this->pessoa('Joana Prado');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Feito pela Maria');
        $this->registrar(self::ONTEM.' 13:00', $joana, null, DescricaoAtividade::SenhaIncorreta->value, 'acessos');

        $resposta = $this->get($this->periodo(self::ONTEM, self::ONTEM, ['pessoa' => $joana->id]))
            ->assertOk()
            ->assertSee('Tentativa de entrada com senha incorreta na conta de Joana Prado')
            ->assertDontSee('Feito pela Maria')
            ->assertSeeInOrder(['data-pessoa-nome="Joana Prado"', 'Joana Prado', '0 ações'], false)
            ->assertSee('data-total-pessoas>1<', false);

        $this->assertNaMesmaTag($resposta, 'data-pessoa-nome="Joana Prado"', 'aria-current="true"');
        $this->assertNaMesmaTag($resposta, 'data-pessoa-nome="Joana Prado"', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
        $this->assertNaoNaMesmaTag($resposta, 'data-pessoa-todas', 'aria-current');

        // Sem filtro, ela nao aparece: so quem agiu logado entra na coluna.
        $this->get($this->periodo(self::ONTEM, self::ONTEM))->assertOk()->assertDontSee('data-pessoa-nome="Joana Prado"', false);
    }

    // ── Detalhe de uma acao ───────────────────────────────────────────────

    public function test_detalhe_mostra_antes_e_depois_ip_navegador_resumido_e_request_id(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana', 'telefone' => '11999990000']);

        activity('alteracoes')
            ->performedOn($cliente)
            ->causedBy($this->a['usuario'])
            ->event('updated')
            ->withProperties([
                'attributes' => ['telefone' => '11888880000'],
                'old' => ['telefone' => '11999990000'],
                'request_id' => 'req-7f3a9c',
            ])
            ->createdAt(CarbonImmutable::parse(self::ONTEM.' 10:00', self::SP)->utc())
            ->tap(function (Atividade $atividade): void {
                $atividade->ip = '203.0.113.7';
                $atividade->navegador = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
            })
            ->log('updated');

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee("Maria Souza alterou o telefone do cliente 'Ana' de 11999990000 para 11888880000")
            ->assertSeeInOrder(['<details', 'aud-detalhe', 'Antes', 'Depois', 'Telefone', '11999990000', '11888880000', '</details>'], false)
            ->assertSee('203.0.113.7')
            ->assertSee('Chrome no Windows')
            ->assertSee('req-7f3a9c')
            // O painel da direita nasce vazio: o JS da tela o preenche com o detalhe clicado.
            ->assertSeeInOrder(['id="aud-painel"', 'data-painel-conteudo', 'Clique numa ação para ver o que mudou e de onde veio.'], false);
    }

    public function test_operacao_agrupada_mostra_os_sub_itens(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 50]);
        $this->ontemAs('10:00');

        $this->numaOperacao(function () use ($cliente, $servico): void {
            $cliente->delete();
            $servico->update(['valor' => 70]);
        });

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-totais>1 ação · 2 registros ·', false)
            ->assertSeeInOrder([
                'Linha do tempo',
                "Maria Souza excluiu o cliente 'Ana'",
                '+1 registro nesta operação',
                'Nesta mesma operação',
                "Maria Souza alterou o preço do serviço 'Corte' de R$ 50,00 para R$ 70,00",
            ]);
    }

    // ── Paginacao pelo cursor ─────────────────────────────────────────────

    public function test_carregar_mais_e_um_link_para_a_pagina_seguinte(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], "Registro {$i}");
        }

        $primeira = $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();
        /** @var CursorPaginator<int, Atividade> $pagina */
        $pagina = $primeira->viewData('atividades');
        $proxima = (string) $pagina->nextPageUrl();

        $primeira->assertSee('Carregar mais')->assertSee('Registro 50')->assertDontSee('data-voltar-ao-inicio', false);
        $this->assertNaMesmaTag($primeira, 'data-carregar-mais', $this->href($proxima));
        $this->assertNaMesmaTag($primeira, 'data-fim-lista', 'hidden');

        $segunda = $this->get($proxima)
            ->assertOk()
            ->assertSee('Registro 0')
            ->assertDontSee('Registro 50')
            ->assertDontSee('data-carregar-mais', false)
            ->assertSee('Voltar ao início')
            ->assertSee('Fim do dia · 51 ações');

        $this->assertNaMesmaTag($segunda, 'data-voltar-ao-inicio', $this->href($this->periodo(self::ONTEM, self::ONTEM)));
        $this->assertNaoNaMesmaTag($segunda, 'data-fim-lista', 'hidden');
    }

    /** O cursor atravessa a virada do dia dentro do periodo: a pagina 2 traz o resto, sem repetir. */
    public function test_cursor_num_periodo_de_varios_dias_traz_o_resto_sem_repetir(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->registrar(self::ANTEONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], sprintf('Dia 17 #%02d', $i));
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], sprintf('Dia 18 #%02d', $i));
        }

        $primeira = $this->get($this->periodo(self::ANTEONTEM, self::ONTEM))->assertOk();
        /** @var CursorPaginator<int, Atividade> $p1 */
        $p1 = $primeira->viewData('atividades');
        $this->assertCount(50, $p1->items());

        $segunda = $this->get((string) $p1->nextPageUrl())
            ->assertOk()
            ->assertSee('Dia 17 #00')
            ->assertDontSee('Dia 18 #')
            ->assertSee('data-grupo="2026-11-17"', false);
        /** @var CursorPaginator<int, Atividade> $p2 */
        $p2 = $segunda->viewData('atividades');

        $ids1 = collect($p1->items())->pluck('id');
        $ids2 = collect($p2->items())->pluck('id');
        $this->assertCount(10, $ids2);
        $this->assertNull($p2->nextCursor());
        $this->assertSame([], $ids1->intersect($ids2)->values()->all(), 'nenhuma linha nas duas paginas');
        $this->assertCount(60, $ids1->merge($ids2)->unique());
    }

    /** Uma operacao com linhas dos dois lados da fronteira do cursor avisa nas duas paginas. */
    public function test_operacao_partida_entre_paginas_avisa_nas_duas(): void
    {
        $this->numaOperacao(function (): void {
            foreach (['Parte A', 'Parte B', 'Parte C'] as $parte) {
                $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], $parte);
            }
        });
        for ($i = 0; $i < 49; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], "Avulso {$i}");
        }

        $primeira = $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Parte C')
            ->assertSee('continua mais abaixo')
            ->assertDontSee('começou mais acima');

        $proxima = (string) $primeira->viewData('atividades')->nextPageUrl();

        $this->get($proxima)
            ->assertOk()
            ->assertSee('Parte B')
            ->assertSee('começou mais acima')
            ->assertDontSee('continua mais abaixo');
    }

    /**
     * Fronteira exatamente entre duas operacoes: a que fecha a pagina 1 e a que abre a 2 estao
     * inteiras (linhas do mesmo segundo, ids vizinhos) — nenhuma avisa.
     */
    public function test_operacoes_inteiras_dos_dois_lados_da_fronteira_nao_avisam(): void
    {
        foreach (['08:00' => 'Abre a pagina 2', '08:30' => 'Fecha a pagina 1'] as $hora => $rotulo) {
            $this->numaOperacao(function () use ($hora, $rotulo): void {
                foreach (['A', 'B', 'C'] as $parte) {
                    $this->registrar(self::ONTEM.' '.$hora, $this->a['empresa'], $this->a['usuario'], "{$rotulo} {$parte}");
                }
            });
        }
        for ($i = 0; $i < 47; $i++) {
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], "Avulso {$i}");
        }

        $primeira = $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Fecha a pagina 1')
            ->assertDontSee('Abre a pagina 2')
            ->assertDontSee('continua mais abaixo');

        $this->get((string) $primeira->viewData('atividades')->nextPageUrl())
            ->assertOk()
            ->assertSee('Abre a pagina 2')
            ->assertDontSee('começou mais acima');
    }

    /** A parte da operacao que o filtro esconde nao esta em pagina nenhuma: nao e "continuacao". */
    public function test_parte_da_operacao_fora_do_filtro_nao_conta_como_continuacao(): void
    {
        $this->registrar(self::ONTEM.' 08:00', $this->a['empresa'], $this->a['usuario'], 'Alteracao antiga');
        $this->numaOperacao(function (): void {
            $this->registrar(self::ONTEM.' 08:30', $this->a['usuario'], $this->a['usuario'], 'Acesso da operacao', 'acessos');
            $this->registrar(self::ONTEM.' 08:31', $this->a['empresa'], $this->a['usuario'], 'Alteracao da operacao');
        });
        for ($i = 0; $i < 49; $i++) {
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], "Avulso {$i}");
        }

        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'alteracoes']))
            ->assertOk()
            ->assertSee('Alteracao da operacao')
            ->assertSee('Carregar mais')
            ->assertDontSee('continua mais abaixo');
    }

    public function test_operacao_inteira_na_pagina_nao_avisa_nada(): void
    {
        $this->numaOperacao(function (): void {
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Parte A');
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Parte B');
        });

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertDontSee('continua mais abaixo')
            ->assertDontSee('começou mais acima');
    }

    // ── O bloco JSON (o "Carregar mais" do JS) ────────────────────────────

    public function test_json_traz_so_o_bloco_de_itens_e_o_endereco_do_proximo(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], "Registro {$i}");
        }

        $bloco = $this->getJson($this->tela(['dia' => self::ONTEM]))->assertOk()->assertJsonStructure(['html', 'proxima']);
        $html = (string) $bloco->json('html');
        $proxima = $bloco->json('proxima');

        $this->assertStringContainsString('Registro 50', $html);
        $this->assertStringContainsString('data-grupo="2026-11-18T10"', $html);
        $this->assertStringContainsString('class="aud-item', $html);
        $this->assertStringContainsString('<details', $html);
        $this->assertStringNotContainsString('data-lista-auditoria', $html, 'so os itens, sem a lista');
        $this->assertStringNotContainsString('Pontos de atenção', $html, 'sem a coluna Resumo');
        $this->assertStringNotContainsString('<html', $html);

        // O mesmo endereco do "Carregar mais" da tela.
        $tela = $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();
        $this->assertSame((string) $tela->viewData('atividades')->nextPageUrl(), $proxima);

        $ultimo = $this->getJson((string) $proxima)->assertOk()->assertJsonPath('proxima', null);
        $this->assertStringContainsString('Registro 0', (string) $ultimo->json('html'));
        $this->assertStringNotContainsString('Registro 50', (string) $ultimo->json('html'));
    }

    public function test_json_num_periodo_de_varios_dias_continua_no_dia_certo(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->registrar(self::ANTEONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], sprintf('Dia 17 #%02d', $i));
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], sprintf('Dia 18 #%02d', $i));
        }

        $primeiro = $this->getJson($this->periodo(self::ANTEONTEM, self::ONTEM))->assertOk();
        $this->assertStringContainsString('data-grupo="2026-11-18"', (string) $primeiro->json('html'));

        $segundo = $this->getJson((string) $primeiro->json('proxima'))->assertOk()->assertJsonPath('proxima', null);
        $html = (string) $segundo->json('html');
        $this->assertStringContainsString('data-grupo="2026-11-17"', $html, 'o JS tira o cabecalho repetido na emenda');
        $this->assertStringContainsString('Dia 17 #00', $html);
        $this->assertStringNotContainsString('Dia 18 #', $html);
    }

    /**
     * O mesmo endereco serve a tela e o bloco JSON: sem `Vary: Accept`, o cache do navegador
     * (voltar/avancar) pode devolver o JSON no lugar da pagina.
     */
    public function test_tela_e_bloco_json_avisam_que_variam_pelo_accept(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Rotina do dia');

        $tela = $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();
        $this->assertContains('Accept', $tela->baseResponse->getVary());

        $bloco = $this->getJson($this->tela(['dia' => self::ONTEM]))->assertOk();
        $this->assertContains('Accept', $bloco->baseResponse->getVary());
    }

    public function test_json_nao_grava_a_ultima_tela(): void
    {
        $this->getJson($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSessionMissing(RecorteAuditoriaRequest::ULTIMA_TELA);
    }

    public function test_json_e_403_para_quem_nao_e_admin(): void
    {
        $this->actingAs($this->gerente());

        $this->getJson($this->tela(['dia' => self::ONTEM]))->assertForbidden();
    }

    public function test_json_com_recorte_invalido_e_422_sem_html(): void
    {
        $this->getJson($this->periodo('2026-11-10', '2026-11-05'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate')
            ->assertJsonMissingPath('html');
    }

    // ── Isolamento ────────────────────────────────────────────────────────

    public function test_outra_rede_nao_aparece_na_tela_na_coluna_nos_filtros_nem_no_json(): void
    {
        $this->criarEmpresaExtra($this->a['rede']->id, 'Filial Norte');
        $b = $this->criarRede('b');
        $b['usuario']->forceFill(['nome' => 'Pessoa Sigilosa'])->saveQuietly();
        $b['empresa']->forceFill(['nome' => 'Unidade Sigilosa'])->saveQuietly();
        $this->criarEmpresaExtra($b['rede']->id, 'Filial Sigilosa');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Feito na rede A');
        $this->registrar(self::ONTEM.' 11:00', $b['empresa'], $b['usuario']->fresh(), 'Feito na rede B');
        // Um ponto de atencao na rede B: nao conta na coluna da rede A.
        activity('alteracoes')->performedOn($b['empresa'])->causedBy($b['usuario']->fresh())->event('deleted')
            ->createdAt(CarbonImmutable::parse(self::ONTEM.' 12:00', self::SP)->utc())->log('deleted');

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Feito na rede A')
            ->assertSee('Filial Norte')
            ->assertDontSee('Feito na rede B')
            ->assertDontSee('Pessoa Sigilosa')
            ->assertDontSee('Unidade Sigilosa')
            ->assertDontSee('Filial Sigilosa')
            ->assertSee('Nenhum ponto de atenção neste dia.')
            ->assertSee('data-total-pessoas>1<', false)
            ->assertViewHas('resumo', fn (ResumoDoPeriodo $r): bool => $r->totalPontos === 0
                && $r->porPessoa->pluck('id')->all() === [$this->a['usuario']->id]);

        $html = (string) $this->getJson($this->tela(['dia' => self::ONTEM]))->assertOk()->json('html');
        $this->assertStringContainsString('Feito na rede A', $html);
        $this->assertStringNotContainsString('Feito na rede B', $html);
        $this->assertStringNotContainsString('Pessoa Sigilosa', $html);
        $this->assertStringNotContainsString('Unidade Sigilosa', $html);

        // Pedir a pessoa ou a unidade da rede B no bloco JSON: recusa, sem dado nenhum.
        $this->getJson($this->tela(['dia' => self::ONTEM, 'pessoa' => $b['usuario']->id]))
            ->assertStatus(422)
            ->assertJsonMissingPath('html');
        $this->getJson($this->tela(['dia' => self::ONTEM, 'unidade' => $b['empresa']->id]))
            ->assertStatus(422)
            ->assertJsonMissingPath('html');
    }

    // ── Recorte invalido ──────────────────────────────────────────────────

    public function test_filtro_invalido_volta_para_a_ultima_tela_aberta_com_os_filtros_validos_e_o_erro(): void
    {
        $b = $this->criarRede('b');
        $anterior = $this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']);
        $this->get($anterior)->assertOk();

        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos', 'pessoa' => $b['usuario']->id]))
            ->assertRedirect(Request::create($anterior)->fullUrl())
            ->assertSessionHasErrors('pessoa');
    }

    public function test_filtro_invalido_sem_tela_aberta_antes_cai_na_auditoria_de_hoje(): void
    {
        $this->from(route('dashboard'))
            ->get($this->tela(['dia' => '2026-11-20']))
            ->assertRedirect($this->tela())
            ->assertSessionHasErrors('dia');
    }

    /** Nunca redireciona para o proprio endereco invalido (seria um laco). */
    public function test_filtro_invalido_nao_volta_para_ele_mesmo(): void
    {
        $invalido = $this->tela(['dia' => '19/11/2026']);

        $this->from($invalido)->get($invalido)->assertRedirect($this->tela());
    }

    /**
     * A URL anterior da sessao pode ser outra tela invalida (um pedido JSON recusado com 422
     * tambem fica como "anterior"): o recorte invalido volta para a ultima tela que abriu de
     * verdade, e seguir o redirect abre a tela — sem as duas se redirecionarem.
     */
    public function test_anterior_invalida_na_sessao_nao_gera_laco_de_redirecionamento(): void
    {
        $invalidoA = $this->tela(['dia' => '2099-01-01']);
        $invalidoB = $this->tela(['dia' => '19/11/2026']);
        $this->getJson($invalidoA)->assertStatus(422);

        $resposta = $this->get($invalidoB)->assertRedirect($this->tela());
        $this->get((string) $resposta->headers->get('Location'))->assertOk();

        $valida = $this->tela(['dia' => self::ONTEM]);
        $this->get($valida)->assertOk();
        $this->getJson($invalidoA)->assertStatus(422);

        $resposta = $this->get($invalidoB)->assertRedirect(Request::create($valida)->fullUrl());
        $this->get((string) $resposta->headers->get('Location'))->assertOk();
    }

    public function test_o_erro_do_filtro_aparece_na_tela_com_os_filtros_anteriores(): void
    {
        $b = $this->criarRede('b');
        $anterior = $this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']);
        $this->get($anterior)->assertOk();

        $resposta = $this->followingRedirects()
            ->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos', 'pessoa' => $b['usuario']->id]))
            ->assertOk()
            ->assertSeeInOrder(['data-erro-periodo', 'Pessoa inválida ou fora da sua rede.'], false)
            ->assertViewHas('periodo', fn (PeriodoAuditoria $p): bool => $p->de === self::ONTEM && $p->ate === self::ONTEM)
            ->assertViewHas('filtros', fn ($filtros) => $filtros->categoria?->value === 'acessos' && $filtros->pessoa === null);

        // O select so ganha o vermelho; o texto do erro fica no alerta da barra.
        $this->assertNaMesmaTag($resposta, 'id="filtro-pessoa"', 'is-invalid');
    }

    public function test_periodo_invalido_aparece_no_alerta_da_barra(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();

        $this->followingRedirects()
            ->get($this->periodo('2026-11-10', '2026-11-05'))
            ->assertOk()
            ->assertSeeInOrder(['data-erro-periodo', 'O fim do período deve ser igual ou posterior ao início.'], false)
            ->assertViewHas('periodo', fn (PeriodoAuditoria $p): bool => $p->de === self::ONTEM);
    }

    /**
     * A tela mostra os erros so na barra: sem a lista de erros do layout e sem o SweetAlert
     * "Revise os campos destacados" (que repetiriam a mesma mensagem mais duas vezes).
     */
    public function test_erro_aparece_uma_vez_so_no_alerta_da_barra(): void
    {
        $b = $this->criarRede('b');
        $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();

        $resposta = $this->followingRedirects()
            ->get($this->tela(['de' => '2026-11-10', 'ate' => '2026-11-05', 'pessoa' => $b['usuario']->id]))
            ->assertOk()
            ->assertDontSee('Revise os campos destacados');
        $html = (string) $resposta->getContent();

        $this->assertSame(1, substr_count($html, 'O fim do período deve ser igual ou posterior ao início.'));
        $this->assertSame(1, substr_count($html, 'Pessoa inválida ou fora da sua rede.'));
        $this->assertSame(1, substr_count($html, 'alert-danger'), 'so o alerta da barra');
        $resposta->assertSeeInOrder(['data-erro-periodo', 'O fim do período', 'Pessoa inválida'], false);
    }
}
