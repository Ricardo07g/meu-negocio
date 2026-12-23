<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Enums\{FormatoExportacao, StatusExportacao};
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Seguranca\Enums\ModoExportacao;
use App\Modules\Seguranca\Services\{ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade};
use App\Modules\Seguranca\Support\PasseDeDownload;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Bus, Storage};
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * "A cada download" (spec 2026-12-20, secao 6): com o item de exportacao ligado nesse modo, cada
 * download (arquivo do extrato, planilha e PDF da auditoria) pede um codigo novo. O codigo vira uma
 * passagem de uso unico, presa a URL exata, que vale 5 minutos e so nasce da confirmacao que o
 * proprio download pediu — nunca da senha, de outra acao ou do mesmo passo de 30 s. Pedir o
 * extrato segue so a confirmacao normal. Depois de confirmar, a pessoa volta para a tela de onde
 * pediu e o download comeca sozinho.
 */
class ExportacaoACadaDownloadTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const SUCESSO = 'Identidade confirmada. O download vai começar.';

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $usuario;

    private Conta $conta;

    /** @var list<string> */
    private array $codigosDeRecuperacao;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Storage::fake('r2');

        // Explicito (a suite ja roda assim): a barreira nao depende da confirmacao das rotas criticas.
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->usuario] = $this->criarRedeAutenticada();
        $this->conta = Conta::where('empresa_id', $this->empresa->id)->where('eh_caixa_padrao', true)->firstOrFail();

        $this->codigosDeRecuperacao = $this->ativarDoisFatores($this->usuario);
        $this->definirModo(ModoExportacao::CadaDownload);
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    private function definirModo(ModoExportacao $modo): void
    {
        $this->rede->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo', 'confirmacao_exportacao_modo' => $modo])->save();

        // O usuario logado e a mesma instancia em todas as requisicoes do teste.
        $this->usuario->unsetRelation('rede');
    }

    /** O google2fa le `time()`, nao o Carbon: libera o passo ja usado para um segundo codigo valido. */
    private function liberarProximoCodigo(): void
    {
        $this->usuario->forceFill(['two_factor_ultimo_passo' => null])->save();
    }

    private function confirmarCom(string $valor): TestResponse
    {
        return $this->post(route('identidade.confirmar.enviar'), ['valor' => $valor]);
    }

    private function confirmarComCodigo(): TestResponse
    {
        return $this->confirmarCom($this->codigoAtual($this->usuario));
    }

    private function exportacaoPronta(string $nome = 'extrato.csv'): Exportacao
    {
        Storage::disk('r2')->put('exportacoes/'.$nome, "Data;Tipo\n");

        return Exportacao::create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'conta_id' => $this->conta->id,
            'usuario_id' => $this->usuario->id,
            'formato' => FormatoExportacao::Csv,
            'periodo_inicio' => '2026-07-01',
            'periodo_fim' => '2026-07-31',
            'status' => StatusExportacao::Pronto,
            'disco' => 'r2',
            'caminho' => 'exportacoes/'.$nome,
            'nome_arquivo' => $nome,
        ]);
    }

    private function urlBaixar(Exportacao $exportacao): string
    {
        return route('contas.exportacoes.baixar', ['conta' => $this->conta, 'exportacao' => $exportacao]);
    }

    private function dia(int $diasAtras = 1): string
    {
        return now('America/Sao_Paulo')->subDays($diasAtras)->toDateString();
    }

    /**
     * A URL como o servidor a ve (`fullUrl()` ordena a query string): e a que a passagem guarda e a
     * que o download automatico pede.
     */
    private function normalizada(string $url): string
    {
        return Request::create($url)->fullUrl();
    }

    private function urlPlanilha(string $formato = 'csv', int $diasAtras = 1): string
    {
        $dia = $this->dia($diasAtras);

        return $this->normalizada(route('auditoria.exportar', ['de' => $dia, 'ate' => $dia, 'formato' => $formato]));
    }

    private function urlPdf(int $diasAtras = 1): string
    {
        $dia = $this->dia($diasAtras);

        return $this->normalizada(route('auditoria.pdf', ['de' => $dia, 'ate' => $dia]));
    }

    /**
     * Os tres downloads cobertos pelo modo, cada um com a tela de onde e pedido.
     *
     * @return array<string, array{url: string, origem: string}>
     */
    private function downloads(): array
    {
        return [
            'arquivo do extrato' => [
                'url' => $this->urlBaixar($this->exportacaoPronta()),
                'origem' => route('contas.extrato', $this->conta),
            ],
            'planilha da auditoria' => ['url' => $this->urlPlanilha(), 'origem' => route('auditoria.index')],
            'pdf da auditoria' => ['url' => $this->urlPdf(), 'origem' => route('auditoria.index')],
        ];
    }

    private function exportarExtrato(): TestResponse
    {
        return $this->post(route('contas.exportar', $this->conta), [
            'de' => '2026-07-01',
            'ate' => '2026-07-31',
            'formato' => 'csv',
        ]);
    }

    private function assertBaixou(TestResponse $resposta, string $download): void
    {
        $resposta->assertOk();
        $this->assertStringContainsString('attachment', (string) $resposta->headers->get('content-disposition'), "O {$download} devia ser entregue.");
    }

    private function assertPedeCodigo(TestResponse $resposta, string $download): void
    {
        $this->assertTrue($resposta->isRedirect(route('identidade.confirmar')), "O {$download} devia pedir o código.");
    }

    // ── O codigo vale um download ─────────────────────────────────────────

    public function test_cada_download_pede_codigo_mesmo_com_janela_aberta(): void
    {
        // Janela de 15 min aberta pelo codigo do app (fora de um download).
        $this->confirmarComCodigo()
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR, 'codigo');

        foreach ($this->downloads() as $nome => $download) {
            $this->assertPedeCodigo($this->get($download['url']), $nome);
            $this->getJson($download['url'])
                ->assertStatus(423)
                ->assertJson(['confirmar_url' => route('identidade.confirmar')]);
        }
    }

    public function test_codigo_vale_um_download_so(): void
    {
        foreach ($this->downloads() as $nome => $download) {
            $this->liberarProximoCodigo();

            $this->assertPedeCodigo($this->from($download['origem'])->get($download['url']), $nome);
            $this->confirmarComCodigo()->assertSessionHasNoErrors();

            $this->assertBaixou($this->get($download['url']), $nome);
            $this->assertPedeCodigo($this->get($download['url']), "segundo {$nome}");
        }
    }

    public function test_codigo_de_recuperacao_tambem_vale_um_download(): void
    {
        $url = $this->urlPlanilha();

        $this->assertPedeCodigo($this->get($url), 'planilha');
        $this->confirmarCom($this->codigosDeRecuperacao[0])->assertSessionHasNoErrors();

        $this->assertBaixou($this->get($url), 'planilha');
        $this->assertPedeCodigo($this->get($url), 'segunda planilha');
    }

    public function test_passe_nao_serve_para_outro_arquivo(): void
    {
        $outraExportacao = $this->exportacaoPronta('outro.csv');
        $pedidos = [
            'outro formato da planilha' => [$this->urlPlanilha('csv'), $this->urlPlanilha('xlsx')],
            'outro dia da planilha' => [$this->urlPlanilha('csv', 1), $this->urlPlanilha('csv', 2)],
            'outro dia do pdf' => [$this->urlPdf(1), $this->urlPdf(2)],
            'pdf em vez da planilha' => [$this->urlPlanilha(), $this->urlPdf()],
            'outro arquivo do extrato' => [$this->urlBaixar($this->exportacaoPronta()), $this->urlBaixar($outraExportacao)],
        ];

        foreach ($pedidos as $caso => [$pedido, $outro]) {
            // A auditoria aceita 10 exportacoes por minuto por pessoa: cada caso num minuto novo.
            $this->travel(61)->seconds();
            $this->liberarProximoCodigo();

            $this->get($pedido);
            $this->confirmarComCodigo()->assertSessionHasNoErrors();

            $this->assertPedeCodigo($this->get($outro), $caso);
            // O passe continua preso ao arquivo pedido.
            $this->assertBaixou($this->get($pedido), $caso);
        }
    }

    public function test_passe_expira_em_5_minutos(): void
    {
        $url = $this->urlPlanilha();

        $this->get($url);
        $this->confirmarComCodigo()->assertSessionHasNoErrors();

        $this->travel(PasseDeDownload::VALIDADE_PASSE_MINUTOS)->minutes();
        $this->travel(1)->seconds();

        // A janela de 15 min continua aberta: quem barra e o passe vencido.
        $this->assertLessThan(15 * 60, now()->timestamp - (int) session(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM));
        $this->assertPedeCodigo($this->get($url), 'planilha depois de 5 minutos');
    }

    public function test_passe_vale_ate_5_minutos(): void
    {
        $url = $this->urlPlanilha();

        $this->get($url);
        $this->confirmarComCodigo()->assertSessionHasNoErrors();

        $this->travel(PasseDeDownload::VALIDADE_PASSE_MINUTOS)->minutes();

        $this->assertBaixou($this->get($url), 'planilha aos 5 minutos');
    }

    /**
     * O PEDIDO (download barrado, esperando o codigo) tem validade propria, maior que a do passe:
     * quem demora a achar o celular ainda gera a passagem ate 15 minutos depois de clicar.
     */
    public function test_pedido_espera_o_codigo_por_15_minutos(): void
    {
        $url = $this->urlPlanilha();

        $this->assertPedeCodigo($this->get($url), 'planilha');
        $this->travel(15)->minutes();

        $this->confirmarComCodigo()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('download_automatico', $url);
        $this->assertBaixou($this->get($url), 'planilha pedida 15 minutos antes');
    }

    public function test_pedido_vence_depois_de_15_minutos(): void
    {
        $url = $this->urlPlanilha();

        $this->assertPedeCodigo($this->get($url), 'planilha');
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();

        $this->confirmarComCodigo()
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('download_automatico');
        $this->assertSame(null, session(PasseDeDownload::CHAVE_PASSE));
        $this->assertPedeCodigo($this->get($url), 'planilha com o pedido vencido');
    }

    // ── So nasce da confirmacao do proprio download, por segundo fator ───

    public function test_senha_nao_gera_passe(): void
    {
        $url = $this->urlPlanilha();

        // Com o 2FA ligado, a senha nem confirma.
        $this->assertPedeCodigo($this->get($url), 'planilha');
        $this->confirmarCom('password')->assertSessionHasErrors('valor');
        $this->assertPedeCodigo($this->get($url), 'planilha depois da senha');

        // Sem o 2FA (desligado depois do pedido), a senha confirma, mas nao vira passe.
        app(DoisFatoresService::class)->desativar($this->usuario);
        $this->confirmarCom('password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR, 'senha')
            ->assertSessionMissing('download_automatico');
        $this->assertSame(null, session(PasseDeDownload::CHAVE_PASSE));

        $this->ativarDoisFatores($this->usuario);
        $this->assertPedeCodigo($this->get($url), 'planilha com o 2FA religado');
    }

    public function test_codigo_digitado_em_outra_acao_nao_gera_passe(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);
        $url = $this->urlPlanilha();

        // O codigo que abriu a janela para pedir o extrato nao baixa nada.
        $this->from(route('contas.extrato', $this->conta));
        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->confirmarComCodigo()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.')
            ->assertSessionMissing('download_automatico');
        $this->assertPedeCodigo($this->get($url), 'planilha depois de pedir o extrato');

        // O download pediu o codigo, mas outra acao pediu de novo antes: o codigo e dessa acao.
        $this->liberarProximoCodigo();
        $this->app['session']->forget(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM);
        $this->assertPedeCodigo($this->get($url), 'planilha');
        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->confirmarComCodigo()->assertSessionHasNoErrors()->assertSessionMissing('download_automatico');
        $this->assertPedeCodigo($this->get($url), 'planilha depois da outra ação');
    }

    public function test_codigo_da_janela_sobre_o_formulario_nao_libera_download_abandonado(): void
    {
        $url = $this->urlPlanilha();

        // O download pediu o codigo e a pessoa voltou sem digitar.
        $this->assertPedeCodigo($this->get($url), 'planilha');

        // Depois, salvando outra coisa, digita o codigo na janela sobre o formulario (JSON).
        $this->postJson(route('identidade.confirmar.enviar'), ['valor' => $this->codigoAtual($this->usuario)])
            ->assertOk()
            ->assertJson(['confirmada' => true]);

        // O codigo era daquela acao: o arquivo abandonado continua pedindo o proprio codigo.
        $this->assertSame(null, session(PasseDeDownload::CHAVE_PASSE));
        $this->assertPedeCodigo($this->get($url), 'planilha depois da janela de outra ação');
    }

    public function test_mesmo_codigo_no_mesmo_intervalo_nao_gera_segundo_passe(): void
    {
        $planilha = $this->urlPlanilha();
        $pdf = $this->urlPdf();
        $codigo = $this->codigoAtual($this->usuario);

        $this->get($planilha);
        $this->confirmarCom($codigo)->assertSessionHasNoErrors();
        $this->assertBaixou($this->get($planilha), 'planilha');

        // Segundo download no mesmo intervalo de 30 s: o mesmo codigo e recusado como ja usado.
        $this->assertPedeCodigo($this->get($pdf), 'pdf');
        $this->confirmarCom($codigo)
            ->assertSessionHasErrors(['valor' => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO])
            ->assertSessionMissing('download_automatico');
        $this->assertSame(null, session(PasseDeDownload::CHAVE_PASSE));
        $this->assertPedeCodigo($this->get($pdf), 'pdf com o código repetido');
    }

    public function test_confirmacao_exigida_por_risco_nao_usa_o_passe(): void
    {
        $url = $this->urlPlanilha();

        $this->get($url);
        $this->confirmarComCodigo()->assertSessionHasNoErrors();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);

        $this->assertPedeCodigo($this->get($url), 'planilha com a confirmação exigida');
    }

    // ── Pedir o extrato e o modo da janela ───────────────────────────────

    public function test_pedir_o_extrato_segue_a_janela_da_parte(): void
    {
        // Pedir o extrato nao entrega arquivo: pede o codigo uma vez (a parte Exportacoes esta
        // marcada, com a chave do ambiente em qualquer valor — ADR-0038) e a janela vale para os seguintes.
        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(0, Exportacao::count());

        $this->confirmarComCodigo()->assertSessionHasNoErrors();
        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));
        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));
        $this->assertSame(2, Exportacao::count());
    }

    public function test_modo_janela_continua_como_hoje(): void
    {
        $this->definirModo(ModoExportacao::Janela);

        foreach ($this->downloads() as $nome => $download) {
            $this->liberarProximoCodigo();
            $this->app['session']->forget(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM);

            $this->assertPedeCodigo($this->from($download['origem'])->get($download['url']), $nome);
            $this->confirmarComCodigo()
                ->assertRedirect($download['origem'])
                ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.')
                ->assertSessionMissing('download_automatico');

            // A janela de 15 min libera o mesmo download quantas vezes for.
            $this->assertBaixou($this->get($download['url']), $nome);
            $this->assertBaixou($this->get($download['url']), "segundo {$nome}");
        }
    }

    // ── Depois de confirmar, o download comeca sozinho ───────────────────

    public function test_depois_de_confirmar_volta_com_o_download_automatico(): void
    {
        foreach ($this->downloads() as $nome => $download) {
            $this->liberarProximoCodigo();

            $this->from($download['origem'])->get($download['url']);
            $this->confirmarComCodigo()
                ->assertRedirect($download['origem'])
                ->assertSessionHas('sucesso', self::SUCESSO)
                ->assertSessionHas('download_automatico', $download['url']);

            $this->get($download['origem'])
                ->assertOk()
                ->assertSee('<meta name="download-automatico" content="'.e($download['url']).'">', false)
                ->assertSee(self::SUCESSO)
                ->assertSee('href="'.e($download['url']).'"', false)
                ->assertSee('Baixar o arquivo')
                // O gancho que o mn-admin.js troca pelo aviso quando o download comeca sozinho.
                ->assertSee('data-download-automatico-botao', false);

            // O flash some na tela seguinte: o download comeca uma vez.
            $this->get($download['origem'])->assertDontSee('name="download-automatico"', false);

            $this->assertBaixou($this->get($download['url']), $nome);
        }
    }

    public function test_sem_pagina_anterior_o_download_comeca_no_painel(): void
    {
        $url = $this->urlPlanilha();

        // A pagina anterior e o proprio download (endereco digitado, sem Referer util): nenhum destino.
        $this->from($url)->get($url);
        $this->confirmarComCodigo()
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('download_automatico', $url);
    }

    public function test_download_automatico_nunca_aponta_para_outro_site(): void
    {
        $this->get($this->urlPlanilha());
        $this->withSession([PasseDeDownload::CHAVE_PEDIDO => ['url' => 'https://outro-site.exemplo.test/arquivo.csv', 'em' => now()->timestamp]]);

        $this->confirmarComCodigo()
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('download_automatico');

        $this->get(route('dashboard'))->assertDontSee('outro-site.exemplo.test', false);
    }

    public function test_layout_de_autenticacao_tambem_mostra_o_download(): void
    {
        $url = $this->urlPlanilha();
        $this->app['auth']->forgetGuards();

        $this->withSession(['sucesso' => self::SUCESSO, 'download_automatico' => $url])
            ->get(route('login'))
            ->assertOk()
            ->assertSee('<meta name="download-automatico" content="'.e($url).'">', false)
            ->assertSee('Baixar o arquivo')
            ->assertSee('data-download-automatico-botao', false);
    }

    /**
     * Depois do download automatico, o botao nao fica pedindo outro codigo (o passe foi usado): o
     * mn-admin.js troca o botao pelo aviso. Sem JS, o botao continua. O clique real prova o efeito.
     */
    public function test_script_troca_o_botao_pelo_aviso_quando_o_download_comeca(): void
    {
        $js = (string) file_get_contents(public_path('js/mn-admin.js'));

        $this->assertStringContainsString('[data-download-automatico-botao]', $js);
        $this->assertStringContainsString('O download começou. Confira a pasta de downloads.', $js);
    }
}
