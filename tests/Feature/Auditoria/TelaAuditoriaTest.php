<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Models\Atividade;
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
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A tela do relatorio diario da auditoria, como o dono da rede a usa: o dia narrado, o
 * resumo, os pontos de atencao, quem fez o que, o detalhe de cada acao e a navegacao entre
 * dias e paginas — sempre com os filtros junto.
 */
class TelaAuditoriaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** Dia consultado: as fixtures (rede, empresa, usuarios) nascem "hoje" e nao entram nele. */
    private const ONTEM = '2026-11-18';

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

    /** URL da tela no formato que ela mesma monta: dia primeiro, depois os filtros na ordem do form. */
    private function tela(array $parametros = []): string
    {
        return route('auditoria.index', $parametros);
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

    // ── O dia na tela ─────────────────────────────────────────────────────

    public function test_admin_ve_as_frases_as_pessoas_e_os_pontos_de_atencao_do_dia(): void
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
            ->assertSee('data-kpi="acoes">2<', false)
            ->assertSee('data-kpi="pessoas">2<', false)
            ->assertSee('data-kpi="pontos">1<', false)
            ->assertSeeInOrder(['Pontos de atenção', "João Lima excluiu a despesa 'Aluguel' (R$ 2.000,00)", 'Por pessoa', 'João Lima', 'Maria Souza'])
            ->assertSeeInOrder([
                'Linha do tempo',
                '10:40', "João Lima excluiu a despesa 'Aluguel' (R$ 2.000,00)",
                '09:15', "Maria Souza cadastrou o cliente 'Ana'",
            ]);
    }

    /** Um estorno conta como estorno E como cancelamento (a parcela pendente): o total e 1, nao 2. */
    public function test_total_de_pontos_e_o_real_e_os_tipos_sao_so_o_detalhe(): void
    {
        $pagamento = PagamentoFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'valor_total' => 200]);
        $paga = ParcelaPagamentoFactory::new()->paga()->create(['pagamento_id' => $pagamento->id, 'numero' => 1, 'total' => 2, 'valor' => 100]);
        ParcelaPagamentoFactory::new()->create(['pagamento_id' => $pagamento->id, 'numero' => 2, 'total' => 2, 'valor' => 100]);
        BaixaPagamentoFactory::new()->create(['parcela_pagamento_id' => $paga->id, 'valor' => 100]);
        $this->ontemAs('10:00');

        $this->numaOperacao(fn () => app(CaixaService::class)->estornarPagamento($pagamento->fresh()));

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('data-kpi="pontos">1<', false)
            ->assertDontSee('data-kpi="pontos">2<', false)
            ->assertSee('Cancelamento · 1')
            ->assertSee('Estorno · 1')
            ->assertDontSee('Exclusão · 0');
    }

    public function test_dia_sem_movimento_mostra_um_estado_vazio_amigavel(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Nenhuma movimentação neste dia')
            ->assertSee('data-kpi="acoes">0<', false)
            ->assertDontSee('Carregar mais');
    }

    public function test_filtro_sem_resultado_oferece_limpar_os_filtros(): void
    {
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Alteracao do dia');

        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'exportacoes']))
            ->assertOk()
            ->assertDontSee('Alteracao do dia')
            ->assertSee('Nenhuma ação com esses filtros')
            ->assertSee($this->tela(['dia' => self::ONTEM]));
    }

    public function test_outra_rede_nao_aparece_na_tela_nem_nos_filtros(): void
    {
        $this->criarEmpresaExtra($this->a['rede']->id, 'Filial Norte');
        $b = $this->criarRede('b');
        $b['usuario']->forceFill(['nome' => 'Pessoa Sigilosa'])->saveQuietly();
        $b['empresa']->forceFill(['nome' => 'Unidade Sigilosa'])->saveQuietly();
        $this->criarEmpresaExtra($b['rede']->id, 'Filial Sigilosa');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Feito na rede A');
        $this->registrar(self::ONTEM.' 11:00', $b['empresa'], $b['usuario']->fresh(), 'Feito na rede B');

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertSee('Feito na rede A')
            ->assertSee('Filial Norte')
            ->assertDontSee('Feito na rede B')
            ->assertDontSee('Pessoa Sigilosa')
            ->assertDontSee('Unidade Sigilosa')
            ->assertDontSee('Filial Sigilosa');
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
            ->assertSeeInOrder(['<details', 'Antes', 'Depois', 'Telefone', '11999990000', '11888880000', '</details>'], false)
            ->assertSee('203.0.113.7')
            ->assertSee('Chrome no Windows')
            ->assertSee('req-7f3a9c');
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
            ->assertSee('data-kpi="acoes">1<', false)
            ->assertSeeInOrder([
                'Linha do tempo',
                "Maria Souza excluiu o cliente 'Ana'",
                'Nesta mesma operação',
                "Maria Souza alterou o preço do serviço 'Corte' de R$ 50,00 para R$ 70,00",
            ]);
    }

    // ── Navegacao entre dias ──────────────────────────────────────────────

    public function test_navegar_entre_dias_mantem_os_filtros(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos', 'modulo' => 'usuarios']))
            ->assertOk()
            ->assertSee($this->tela(['dia' => '2026-11-17', 'categoria' => 'acessos', 'modulo' => 'usuarios']))
            ->assertSee($this->tela(['dia' => self::HOJE, 'categoria' => 'acessos', 'modulo' => 'usuarios']))
            // O seletor de data leva os filtros junto. O menu de exportar tambem os leva, entao o
            // recorte vai do formulario do seletor ate o proprio campo do dia.
            ->assertSeeInOrder(['data-ir-para-o-dia', 'name="categoria" value="acessos"', 'name="modulo" value="usuarios"', 'aria-label="Ir para o dia"'], false);
    }

    public function test_proximo_dia_fica_desabilitado_em_hoje(): void
    {
        $this->get($this->tela())
            ->assertOk()
            ->assertSee('data-dia="proximo" disabled', false)
            ->assertDontSee($this->tela(['dia' => '2026-11-20']))
            ->assertSee($this->tela(['dia' => self::ONTEM]));
    }

    public function test_ontem_tem_o_proximo_dia_como_link(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertDontSee('data-dia="proximo" disabled', false)
            ->assertSee($this->tela(['dia' => self::HOJE]));
    }

    // ── Por pessoa ────────────────────────────────────────────────────────

    public function test_clicar_na_pessoa_filtra_por_ela_mantendo_o_dia_e_os_filtros(): void
    {
        $joao = $this->pessoa('João Lima');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $joao, 'Feito pelo João');
        $this->registrar(self::ONTEM.' 11:00', $this->a['empresa'], $this->a['usuario'], 'Feito pela Maria');

        $link = $this->tela(['dia' => self::ONTEM, 'pessoa' => $joao->id, 'categoria' => 'alteracoes']);

        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'alteracoes']))
            ->assertOk()
            ->assertSee($link);

        $this->get($link)
            ->assertOk()
            ->assertSee('Feito pelo João')
            ->assertDontSee('Feito pela Maria')
            // Volta a todas as pessoas sem perder o dia e a categoria.
            ->assertSee($this->tela(['dia' => self::ONTEM, 'categoria' => 'alteracoes']));
    }

    // ── Paginacao pelo cursor ─────────────────────────────────────────────

    public function test_carregar_mais_traz_a_pagina_seguinte(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], "Registro {$i}");
        }

        $primeira = $this->get($this->tela(['dia' => self::ONTEM]))->assertOk();
        /** @var CursorPaginator<int, Atividade> $pagina */
        $pagina = $primeira->viewData('atividades');
        $proxima = (string) $pagina->nextPageUrl();

        $primeira->assertSee('Carregar mais')->assertSee($proxima)->assertSee('Registro 50');

        $this->get($proxima)
            ->assertOk()
            ->assertSee('Registro 0')
            ->assertDontSee('Registro 50')
            ->assertDontSee('Carregar mais')
            ->assertSee('Voltar ao início do dia');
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
            ->assertSee('continua na próxima página')
            ->assertDontSee('começou na página anterior');

        $proxima = (string) $primeira->viewData('atividades')->nextPageUrl();

        $this->get($proxima)
            ->assertOk()
            ->assertSee('Parte B')
            ->assertSee('começou na página anterior')
            ->assertDontSee('continua na próxima página');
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
            ->assertDontSee('continua na próxima página');

        $this->get((string) $primeira->viewData('atividades')->nextPageUrl())
            ->assertOk()
            ->assertSee('Abre a pagina 2')
            ->assertDontSee('começou na página anterior');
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
            ->assertDontSee('continua na próxima página');
    }

    public function test_operacao_inteira_na_pagina_nao_avisa_nada(): void
    {
        $this->numaOperacao(function (): void {
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Parte A');
            $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Parte B');
        });

        $this->get($this->tela(['dia' => self::ONTEM]))
            ->assertOk()
            ->assertDontSee('continua na próxima página')
            ->assertDontSee('começou na página anterior');
    }

    // ── Filtro invalido ───────────────────────────────────────────────────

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

        $this->followingRedirects()
            ->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos', 'pessoa' => $b['usuario']->id]))
            ->assertOk()
            ->assertSee('Pessoa inválida ou fora da sua rede.')
            ->assertSee('is-invalid', false)
            ->assertViewHas('dia', self::ONTEM)
            ->assertViewHas('filtros', fn ($filtros) => $filtros->categoria?->value === 'acessos' && $filtros->pessoa === null);
    }

    // ── Exportacao ────────────────────────────────────────────────────────

    public function test_admin_ve_as_opcoes_de_exportar_o_dia_com_os_filtros(): void
    {
        $this->get($this->tela(['dia' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertOk()
            ->assertSee(route('auditoria.exportar'))
            ->assertSee(route('auditoria.pdf', ['dia' => self::ONTEM, 'categoria' => 'acessos']))
            ->assertSee('Planilha')
            ->assertSee('PDF do dia');
    }
}
