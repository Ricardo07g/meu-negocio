<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, LinhaAuditoria};
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Exports\EscritorAuditoria;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Services\ExportacaoAuditoriaService;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\{ClienteFactory, DespesaFactory, ServicoFactory};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, View};
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader as LeitorXlsx;
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Exportacao da auditoria: planilha (CSV/XLSX) de um periodo e PDF do dia. So o Admin
 * exporta, so a propria rede sai no arquivo, o periodo tem teto e toda exportacao aceita
 * fica na propria trilha (log `exportacoes`).
 */
class ExportacaoAuditoriaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const SP = 'America/Sao_Paulo';

    /** As fixtures (rede, empresa, usuarios) nascem "hoje": os periodos exportados terminam ontem. */
    private const ONTEM = '2026-11-18';

    private const ANTEONTEM = '2026-11-17';

    private const HOJE = '2026-11-19';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        // Relogio em UTC, como o app roda (num fuso diferente o Carbon leria o banco nesse fuso).
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());
        $this->a = $this->criarRedeAutenticada();
        $this->a['rede']->forceFill(['nome' => 'Studio Bela Vista'])->saveQuietly();
        $this->a['empresa']->forceFill(['nome' => 'Matriz Centro'])->saveQuietly();
        $this->a['usuario']->forceFill(['nome' => 'Maria Souza'])->saveQuietly();
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    private function ontemAs(string $hora): void
    {
        $this->travelTo(CarbonImmutable::parse(self::ONTEM.' '.$hora, self::SP)->utc());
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

    private function pessoa(string $nome): Usuario
    {
        $pessoa = $this->criarUsuarioComum($this->a['rede'], $this->a['empresa'], 'Recepcao');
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

    private function numaOperacao(callable $acao): void
    {
        LogBatch::startBatch();

        try {
            $acao();
        } finally {
            LogBatch::endBatch();
        }
    }

    /** @param array<string, mixed> $parametros */
    private function planilha(array $parametros = []): TestResponse
    {
        return $this->get(route('auditoria.exportar', [...['de' => self::ONTEM, 'ate' => self::ONTEM, 'formato' => 'csv'], ...$parametros]));
    }

    /** @return list<list<string>> o CSV baixado, linha a linha (sem o BOM) */
    private function linhasDoCsv(TestResponse $resposta): array
    {
        $conteudo = $resposta->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $conteudo, 'CSV com BOM: o Excel abre com os acentos certos.');

        $arquivo = fopen('php://memory', 'r+');
        fwrite($arquivo, substr($conteudo, strlen("\u{FEFF}")));
        rewind($arquivo);

        $linhas = [];
        while (($linha = fgetcsv($arquivo, null, ';', '"', '')) !== false) {
            $linhas[] = array_map(fn (?string $valor): string => (string) $valor, $linha);
        }
        fclose($arquivo);

        return $linhas;
    }

    /** @return list<list<string>> a primeira aba do XLSX baixado, linha a linha */
    private function linhasDoXlsx(TestResponse $resposta): array
    {
        $caminho = $this->gravarTemporario($resposta->streamedContent());
        $leitor = new LeitorXlsx;
        $leitor->open($caminho);

        $linhas = [];
        foreach ($leitor->getSheetIterator() as $aba) {
            foreach ($aba->getRowIterator() as $linha) {
                $linhas[] = array_map(fn (mixed $valor): string => (string) $valor, $linha->toArray());
            }
            break;
        }
        $leitor->close();
        unlink($caminho);

        return $linhas;
    }

    private function gravarTemporario(string $conteudo): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'auditoria');
        file_put_contents($caminho, $conteudo);

        return $caminho;
    }

    /** @param list<list<string>> $linhas  @return list<string> a coluna "Frase" das linhas de dados */
    private function frases(array $linhas): array
    {
        $coluna = array_search('Frase', EscritorAuditoria::CABECALHO, true);

        return array_map(fn (array $linha): string => $linha[$coluna], array_slice($linhas, 1));
    }

    /** Exportacoes registradas na trilha (sem escopo: confere a rede pela coluna). */
    private function exportacoesRegistradas(): int
    {
        return Atividade::withoutGlobalScopes()
            ->where('log_name', 'exportacoes')
            ->where('description', DescricaoAtividade::ExportouAuditoria->value)
            ->count();
    }

    /**
     * Baixa o PDF e devolve o HTML que virou o PDF (o texto do PDF sai comprimido e por glifo).
     *
     * @param  array<string, mixed>  $parametros
     */
    private function htmlDoPdf(array $parametros): string
    {
        $visao = null;
        View::composer('auditoria::pdf', function ($view) use (&$visao): void {
            $visao ??= $view;
        });

        $this->get(route('auditoria.pdf', $parametros))->assertOk();
        $this->assertNotNull($visao, 'O PDF sai da view auditoria::pdf.');

        return $visao->render();
    }

    // ── Planilha ──────────────────────────────────────────────────────────

    public function test_admin_baixa_o_csv_do_periodo_so_com_a_propria_rede_em_ordem_cronologica(): void
    {
        $b = $this->criarRede('b');
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Feito ontem na rede A');
        $this->registrar(self::ANTEONTEM.' 16:00', $this->a['empresa'], $this->a['usuario'], 'Feito anteontem na rede A');
        $this->registrar(self::ONTEM.' 10:00', $b['empresa'], $b['usuario'], 'Feito na rede B');

        $resposta = $this->planilha(['de' => self::ANTEONTEM, 'ate' => self::ONTEM])->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $resposta->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'attachment; filename=auditoria-studio-bela-vista-2026-11-17-2026-11-18.csv',
            (string) $resposta->headers->get('Content-Disposition'),
        );

        $linhas = $this->linhasDoCsv($resposta);
        $this->assertSame(EscritorAuditoria::CABECALHO, $linhas[0]);
        $this->assertSame(['Feito anteontem na rede A', 'Feito ontem na rede A'], $this->frases($linhas));
    }

    public function test_cada_coluna_da_planilha_vem_pronta_para_ler(): void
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
            ->createdAt(CarbonImmutable::parse(self::ONTEM.' 10:05:30', self::SP)->utc())
            ->tap(function (Atividade $atividade): void {
                $atividade->empresa_id = $this->a['empresa']->id;
                $atividade->ip = '203.0.113.7';
                $atividade->navegador = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
            })
            ->log('updated');

        $linhas = $this->linhasDoCsv($this->planilha()->assertOk());

        $this->assertSame([
            '18/11/2026',
            '10:05:30',
            'Maria Souza',
            'Matriz Centro',
            'Alterações',
            'Clientes',
            "Maria Souza alterou o telefone do cliente 'Ana' de 11999990000 para 11888880000",
            'Telefone: 11999990000 → 11888880000',
            '203.0.113.7',
            'Chrome no Windows',
            'req-7f3a9c',
        ], $linhas[1]);
    }

    /** O lote agrupa na tela; na planilha cada atividade e uma linha, na ordem em que aconteceu. */
    public function test_operacao_em_lote_vira_uma_linha_por_atividade(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana']);
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 50]);
        $this->ontemAs('10:00');

        $this->numaOperacao(function () use ($cliente, $servico): void {
            $servico->update(['valor' => 70]);
            $cliente->delete();
        });
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());

        $linhas = $this->linhasDoCsv($this->planilha()->assertOk());

        $this->assertSame([
            "Maria Souza alterou o preço do serviço 'Corte' de R$ 50,00 para R$ 70,00",
            "Maria Souza excluiu o cliente 'Ana'",
        ], $this->frases($linhas));
    }

    /** A juncao e so da leitura (tela e PDF): a planilha segue 1:1 com a trilha. */
    public function test_planilha_nao_junta_as_linhas_do_mesmo_registro_na_operacao(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 50]);
        $this->ontemAs('10:00');

        $this->numaOperacao(function () use ($servico): void {
            $servico->update(['valor' => 60]);
            $servico->update(['valor' => 70]);
        });
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());

        $this->assertSame([
            "Maria Souza alterou o preço do serviço 'Corte' de R$ 50,00 para R$ 60,00",
            "Maria Souza alterou o preço do serviço 'Corte' de R$ 60,00 para R$ 70,00",
        ], $this->frases($this->linhasDoCsv($this->planilha()->assertOk())));
    }

    public function test_pdf_junta_as_linhas_do_mesmo_registro_na_operacao(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 50]);
        $this->ontemAs('10:00');

        $this->numaOperacao(function () use ($servico): void {
            $servico->update(['valor' => 60]);
            $servico->update(['valor' => 70]);
        });
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());

        $html = $this->htmlDoPdf(['dia' => self::ONTEM]);

        $this->assertStringContainsString('de R$ 50,00 para R$ 70,00', $html);
        $this->assertStringNotContainsString('para R$ 60,00', $html);
    }

    public function test_filtros_da_tela_valem_na_planilha(): void
    {
        $this->registrar(self::ONTEM.' 09:00', $this->a['usuario'], $this->a['usuario'], DescricaoAtividade::Saiu->value, 'acessos');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Alteracao do dia');

        $linhas = $this->linhasDoCsv($this->planilha(['categoria' => 'acessos'])->assertOk());

        $this->assertSame(['Maria Souza saiu do sistema'], $this->frases($linhas));
    }

    public function test_admin_baixa_o_xlsx_com_as_mesmas_linhas(): void
    {
        $b = $this->criarRede('b');
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Feito na rede A');
        $this->registrar(self::ONTEM.' 10:00', $b['empresa'], $b['usuario'], 'Feito na rede B');

        $resposta = $this->planilha(['formato' => 'xlsx'])->assertOk();

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $resposta->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'filename=auditoria-studio-bela-vista-2026-11-18-2026-11-18.xlsx',
            (string) $resposta->headers->get('Content-Disposition'),
        );

        $linhas = $this->linhasDoXlsx($resposta);
        $this->assertSame(EscritorAuditoria::CABECALHO, $linhas[0]);
        $this->assertSame(['Feito na rede A'], $this->frases($linhas));
    }

    /**
     * Quem e auditado escolhe o proprio nome: um nome que comeca com "=" nao pode virar
     * formula no Excel do dono. No CSV a celula ganha um apostrofo na frente; no XLSX ela e
     * gravada como texto.
     */
    public function test_texto_que_parece_formula_sai_como_texto(): void
    {
        $esperto = $this->pessoa('=1+2');
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $esperto, 'Conferiu o caixa');

        $csv = $this->linhasDoCsv($this->planilha()->assertOk());
        $this->assertSame("'=1+2", $csv[1][2]);

        $xlsx = $this->planilha(['formato' => 'xlsx'])->assertOk()->streamedContent();
        $caminho = $this->gravarTemporario($xlsx);
        $zip = new \ZipArchive;
        $zip->open($caminho);
        $aba = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($caminho);

        $this->assertStringNotContainsString('<f>', $aba, 'Nenhuma celula da planilha e formula.');
    }

    public function test_periodo_com_mais_linhas_que_o_teto_corta_e_avisa_na_ultima_linha(): void
    {
        config(['auditoria.exportacao_max_linhas' => 2]);
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Primeira');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Segunda');
        $this->registrar(self::ONTEM.' 11:00', $this->a['empresa'], $this->a['usuario'], 'Terceira');

        $linhas = $this->linhasDoCsv($this->planilha()->assertOk());

        $this->assertCount(4, $linhas, 'Cabecalho, as 2 linhas do teto e o aviso.');
        $this->assertSame(['Primeira', 'Segunda'], $this->frases(array_slice($linhas, 0, 3)));
        $this->assertStringContainsString('limitado a 2 linhas', $linhas[3][0]);
        $this->assertStringContainsString('período menor', $linhas[3][0]);
    }

    public function test_periodo_no_limite_do_teto_nao_avisa(): void
    {
        config(['auditoria.exportacao_max_linhas' => 2]);
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Primeira');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Segunda');

        $linhas = $this->linhasDoCsv($this->planilha()->assertOk());

        $this->assertSame(['Primeira', 'Segunda'], $this->frases($linhas));
    }

    /** Le e narra em lote: dez vezes mais linhas no periodo, as mesmas consultas. */
    public function test_planilha_nao_faz_uma_consulta_por_linha(): void
    {
        foreach (range(1, 3) as $i) {
            $this->registrar(self::ANTEONTEM." 09:0{$i}", $this->a['empresa'], $this->a['usuario'], "Anteontem {$i}");
        }
        foreach (range(10, 39) as $i) {
            $this->registrar(self::ONTEM." 09:{$i}", $this->a['empresa'], $this->a['usuario'], "Ontem {$i}");
        }
        $consultas = function (string $dia): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $linhas = app(ExportacaoAuditoriaService::class)
                ->linhasDoPeriodo((int) $this->a['rede']->id, $dia, $dia, new FiltrosAuditoria)
                ->count();
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertGreaterThan(0, $linhas);

            return $total;
        };

        $this->assertSame($consultas(self::ANTEONTEM), $consultas(self::ONTEM), '3 linhas e 30 linhas, as mesmas consultas');
    }

    /** Console, fila e cron nao tem usuario logado: a leitura da exportacao filtra a rede pedida mesmo assim. */
    public function test_sem_usuario_logado_a_leitura_da_exportacao_fica_na_rede_pedida(): void
    {
        $b = $this->criarRede('b');
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Feito na rede A');
        $this->registrar(self::ONTEM.' 10:00', $b['empresa'], $b['usuario'], 'Feito na rede B');

        $this->app['auth']->forgetGuards();
        $this->assertGuest();

        $linhas = app(ExportacaoAuditoriaService::class)
            ->linhasDoPeriodo((int) $this->a['rede']->id, self::ONTEM, self::ONTEM, new FiltrosAuditoria);

        $this->assertSame(['Feito na rede A'], $linhas->map(fn (LinhaAuditoria $linha): string => $linha->frase)->values()->all());
    }

    // ── Periodo e filtros invalidos ───────────────────────────────────────

    public function test_periodo_de_ate_31_dias_e_aceito(): void
    {
        $this->planilha(['de' => '2026-10-19', 'ate' => self::ONTEM])->assertOk();
    }

    public function test_periodo_com_mais_de_31_dias_e_recusado(): void
    {
        $this->getJson(route('auditoria.exportar', ['de' => '2026-10-18', 'ate' => self::ONTEM, 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate' => 'no máximo 31 dias']);
    }

    public function test_fim_no_futuro_e_recusado(): void
    {
        $this->getJson(route('auditoria.exportar', ['de' => self::ONTEM, 'ate' => '2026-11-20', 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    public function test_amanha_de_sao_paulo_e_recusado_mesmo_quando_ja_e_amanha_em_utc(): void
    {
        // 22h30 em Sao Paulo = 01h30 do dia 20 em UTC.
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 22:30:00', self::SP)->utc());

        $this->getJson(route('auditoria.exportar', ['de' => self::HOJE, 'ate' => '2026-11-20', 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    public function test_fim_antes_do_inicio_e_recusado(): void
    {
        $this->getJson(route('auditoria.exportar', ['de' => self::ONTEM, 'ate' => self::ANTEONTEM, 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    public function test_periodo_incompleto_ou_fora_do_formato_e_recusado(): void
    {
        $this->getJson(route('auditoria.exportar', ['ate' => self::ONTEM, 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('de');

        $this->getJson(route('auditoria.exportar', ['de' => '18/11/2026', 'ate' => self::ONTEM, 'formato' => 'csv']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('de');
    }

    public function test_formato_desconhecido_e_recusado(): void
    {
        $this->getJson(route('auditoria.exportar', ['de' => self::ONTEM, 'ate' => self::ONTEM, 'formato' => 'ods']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('formato');
    }

    public function test_filtro_de_pessoa_de_outra_rede_e_recusado_na_exportacao(): void
    {
        $b = $this->criarRede('b');

        $this->getJson(route('auditoria.exportar', ['de' => self::ONTEM, 'ate' => self::ONTEM, 'formato' => 'csv', 'pessoa' => $b['usuario']->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('pessoa');

        $this->getJson(route('auditoria.pdf', ['dia' => self::ONTEM, 'unidade' => $b['empresa']->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('unidade');
    }

    /** Pela tela (GET HTML): volta para a auditoria aberta, com o erro. */
    public function test_periodo_invalido_pela_tela_volta_para_ela_com_o_erro(): void
    {
        $tela = route('auditoria.index', ['dia' => self::ONTEM, 'categoria' => 'acessos']);
        $this->get($tela)->assertOk();

        $this->get(route('auditoria.exportar', ['de' => '2026-10-01', 'ate' => self::ONTEM, 'formato' => 'csv', 'categoria' => 'acessos']))
            ->assertRedirect(Request::create($tela)->fullUrl())
            ->assertSessionHasErrors('ate');
    }

    // ── Quem pode ─────────────────────────────────────────────────────────

    public function test_exportacao_sem_o_perfil_admin_recebe_403(): void
    {
        $this->actingAs($this->gerente());

        $this->planilha()->assertForbidden();
        $this->planilha(['formato' => 'xlsx'])->assertForbidden();
        $this->get(route('auditoria.pdf', ['dia' => self::ONTEM]))->assertForbidden();
    }

    /** Autoriza antes de validar: quem nao e Admin nao descobre se um periodo ou id e valido. */
    public function test_sem_o_perfil_admin_recebe_403_antes_de_validar(): void
    {
        $this->actingAs($this->gerente());

        $this->getJson(route('auditoria.exportar', ['de' => '2026-01-01', 'ate' => '2027-01-01', 'formato' => 'ods']))->assertForbidden();
        $this->getJson(route('auditoria.pdf', ['dia' => '2027-01-01']))->assertForbidden();
    }

    public function test_visitante_sem_login_e_levado_ao_login(): void
    {
        $this->app['auth']->forgetGuards();

        $this->planilha()->assertRedirect(route('login'));
        $this->get(route('auditoria.pdf', ['dia' => self::ONTEM]))->assertRedirect(route('login'));
    }

    // ── A auditoria da auditoria ──────────────────────────────────────────

    /**
     * Gerar planilha e PDF custa (ate 20 000 linhas, ou um PDF inteiro): 10 por minuto por
     * pessoa, somando planilha e PDF. Outro usuario tem o proprio limite.
     */
    public function test_exportacoes_tem_limite_por_usuario_somando_planilha_e_pdf(): void
    {
        foreach (range(1, 10) as $vez) {
            $this->planilha()->assertOk();
        }

        $this->planilha()->assertStatus(429);
        $this->get(route('auditoria.pdf', ['dia' => self::ONTEM]))->assertStatus(429);
        $this->assertSame(10, Atividade::where('log_name', 'exportacoes')->count(), 'a recusada nao fica na trilha');

        $b = $this->criarRede('b');
        $this->actingAs($b['usuario'])->planilha()->assertOk();
    }

    public function test_exportacao_aceita_fica_na_trilha_com_periodo_formato_e_filtros(): void
    {
        $this->planilha(['de' => self::ANTEONTEM, 'formato' => 'xlsx', 'categoria' => 'acessos'])->assertOk();

        $registro = Atividade::withoutGlobalScopes()->where('log_name', 'exportacoes')->sole();
        $this->assertSame(DescricaoAtividade::ExportouAuditoria->value, $registro->description);
        $this->assertSame($this->a['usuario']->id, (int) $registro->causer_id);
        $this->assertSame($this->a['rede']->id, $registro->rede_id);
        $this->assertSame(self::ANTEONTEM, $registro->properties['de']);
        $this->assertSame(self::ONTEM, $registro->properties['ate']);
        $this->assertSame('xlsx', $registro->properties['formato']);
        $this->assertSame(['categoria' => 'acessos'], $registro->properties['filtros']);
    }

    public function test_exportacao_recusada_nao_fica_na_trilha(): void
    {
        $this->getJson(route('auditoria.exportar', ['de' => '2026-10-01', 'ate' => self::ONTEM, 'formato' => 'csv']))->assertStatus(422);
        $this->getJson(route('auditoria.pdf', ['dia' => '2026-11-20']))->assertStatus(422);
        $this->actingAs($this->gerente());
        $this->planilha()->assertForbidden();
        $this->get(route('auditoria.pdf', ['dia' => self::ONTEM]))->assertForbidden();

        $this->assertSame(0, $this->exportacoesRegistradas());
    }

    // ── PDF do dia ────────────────────────────────────────────────────────

    public function test_admin_baixa_o_pdf_do_dia_e_a_exportacao_fica_na_trilha(): void
    {
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Feito na rede A');

        $resposta = $this->get(route('auditoria.pdf', ['dia' => self::ONTEM]))->assertOk();

        $this->assertSame('application/pdf', $resposta->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'attachment; filename=auditoria-studio-bela-vista-2026-11-18.pdf',
            (string) $resposta->headers->get('Content-Disposition'),
        );
        $this->assertStringStartsWith('%PDF', (string) $resposta->getContent());

        $registro = Atividade::withoutGlobalScopes()->where('log_name', 'exportacoes')->sole();
        $this->assertSame(DescricaoAtividade::ExportouAuditoria->value, $registro->description);
        $this->assertSame(['de' => self::ONTEM, 'ate' => self::ONTEM, 'formato' => 'pdf', 'filtros' => []], [
            'de' => $registro->properties['de'],
            'ate' => $registro->properties['ate'],
            'formato' => $registro->properties['formato'],
            'filtros' => $registro->properties['filtros'],
        ]);
    }

    public function test_pdf_traz_cabecalho_resumo_pontos_de_atencao_e_linha_do_tempo_so_da_rede(): void
    {
        $b = $this->criarRede('b');
        $b['usuario']->forceFill(['nome' => 'Pessoa Sigilosa'])->saveQuietly();
        $joao = $this->pessoa('João Lima');
        $despesa = DespesaFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'nome' => 'Aluguel', 'valor_total' => 2000]);
        $this->registrar(self::ONTEM.' 09:15', $this->a['empresa'], $this->a['usuario'], 'Conferiu o caixa da manha');
        $this->ontemAs('10:40');
        $this->actingAs($joao);
        $despesa->delete();
        $this->actingAs($this->a['usuario']);
        $this->registrar(self::ONTEM.' 11:00', $b['empresa'], $b['usuario']->fresh(), 'Feito na rede B');
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());

        $html = $this->htmlDoPdf(['dia' => self::ONTEM]);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('Studio Bela Vista', $html);
        $this->assertStringContainsString('Todas as unidades', $html);
        $this->assertStringContainsString('quarta-feira, 18 de novembro de 2026', $html);
        $this->assertStringContainsString('Maria Souza', $html);
        $this->assertStringContainsString('19/11/2026 15:00', $html, 'Gerado em: o momento da exportacao, no fuso da auditoria.');
        $this->assertMatchesRegularExpression('/data-resumo="acoes">\s*2\s*</', $html);
        $this->assertMatchesRegularExpression('/data-resumo="pontos">\s*1\s*</', $html);
        $this->assertStringContainsString('Pontos de atenção', $html);
        $this->assertStringContainsString('Linha do tempo', $html);
        $this->assertStringContainsString('10:40', $html);
        $this->assertStringContainsString(e("João Lima excluiu a despesa 'Aluguel' (R$ 2.000,00)"), $html);
        $this->assertStringContainsString('Conferiu o caixa da manha', $html);
        $this->assertStringNotContainsString('Feito na rede B', $html);
        $this->assertStringNotContainsString('Pessoa Sigilosa', $html);
    }

    public function test_pdf_com_unidade_filtrada_mostra_a_unidade_no_cabecalho(): void
    {
        $filial = $this->criarEmpresaExtra($this->a['rede']->id, 'Filial Norte');

        $html = $this->htmlDoPdf(['dia' => self::ONTEM, 'unidade' => $filial->id, 'categoria' => 'acessos']);

        $this->assertStringContainsString('Filial Norte', $html);
        $this->assertStringNotContainsString('Todas as unidades', $html);
        $this->assertStringContainsString('Categoria: Acessos', $html);
    }

    /** Os numeros de um PDF de "so as exclusoes" sao filtrados: o cabecalho tem de dizer isso. */
    public function test_pdf_diz_o_ponto_e_o_so_eles_nos_filtros(): void
    {
        $comPonto = $this->htmlDoPdf(['dia' => self::ONTEM, 'ponto' => 'exclusao']);
        $this->assertStringContainsString('Ponto de atenção: Exclusão', $comPonto);
        $this->assertDoesNotMatchRegularExpression('/Filtros<\/td>\s*<td[^>]*>\s*Nenhum/', $comPonto);

        $soEles = $this->htmlDoPdf(['dia' => self::ONTEM, 'categoria' => 'alteracoes', 'atencao' => 1]);
        $this->assertStringContainsString('Categoria: Alterações · Atenção: só os pontos de atenção', $soEles);

        $semFiltro = $this->htmlDoPdf(['dia' => self::ONTEM]);
        $this->assertMatchesRegularExpression('/Filtros<\/td>\s*<td[^>]*>\s*Nenhum/', $semFiltro);
    }

    public function test_pdf_mostra_quantas_acoes_de_atencao_cada_pessoa_teve(): void
    {
        $joao = $this->pessoa('João Lima');
        $despesa = DespesaFactory::new()->create(['empresa_id' => $this->a['empresa']->id, 'nome' => 'Aluguel', 'valor_total' => 2000]);
        $this->registrar(self::ONTEM.' 09:15', $this->a['empresa'], $this->a['usuario'], 'Conferiu o caixa da manha');
        $this->ontemAs('10:40');
        $this->actingAs($joao);
        $despesa->delete();
        $this->actingAs($this->a['usuario']);
        $this->travelTo(CarbonImmutable::parse(self::HOJE.' 15:00:00', self::SP)->utc());

        $html = $this->htmlDoPdf(['dia' => self::ONTEM]);

        $this->assertStringContainsString('João Lima: 1 ação · 1 de atenção', $html);
        $this->assertMatchesRegularExpression('/Maria Souza: 1 ação\s*<br>/', $html, 'sem "0 de atencao" para quem nao teve');
    }

    public function test_pdf_com_mais_linhas_que_o_teto_mostra_as_mais_recentes_e_avisa(): void
    {
        config(['auditoria.pdf_max_linhas' => 2]);
        $this->registrar(self::ONTEM.' 09:00', $this->a['empresa'], $this->a['usuario'], 'Primeira do dia');
        $this->registrar(self::ONTEM.' 10:00', $this->a['empresa'], $this->a['usuario'], 'Segunda do dia');
        $this->registrar(self::ONTEM.' 11:00', $this->a['empresa'], $this->a['usuario'], 'Terceira do dia');

        $html = $this->htmlDoPdf(['dia' => self::ONTEM]);

        $this->assertStringContainsString('Terceira do dia', $html);
        $this->assertStringContainsString('Segunda do dia', $html);
        $this->assertStringNotContainsString('Primeira do dia', $html);
        $this->assertStringContainsString('as 2 atividades mais recentes de 3', $html);
        $this->assertStringContainsString('A operação mais antiga desta lista pode estar incompleta', $html);
        $this->assertStringContainsString('exporte a planilha deste dia', $html);
    }

    public function test_pdf_de_dia_futuro_e_recusado(): void
    {
        $this->getJson(route('auditoria.pdf', ['dia' => '2026-11-20']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('dia');
    }

    /** O PDF e do dia: um periodo maior e recusado, nunca trocado em silencio pelo primeiro dia. */
    public function test_pdf_de_mais_de_um_dia_e_recusado(): void
    {
        $this->getJson(route('auditoria.pdf', ['de' => self::ANTEONTEM, 'ate' => self::ONTEM]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ate' => 'O PDF é de um dia só — escolha um dia para gerá-lo.']);
        $this->assertSame(0, $this->exportacoesRegistradas());

        // O link da tela (de = ate) continua valendo.
        $this->get(route('auditoria.pdf', ['de' => self::ONTEM, 'ate' => self::ONTEM]))->assertOk();
        $this->assertSame(1, $this->exportacoesRegistradas());
    }
}
