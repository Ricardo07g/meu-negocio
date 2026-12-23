<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Enums\{FormatoExportacao, StatusExportacao};
use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Storage};
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Verificacao em duas etapas para exportar (configuracoes de seguranca, spec 8.5): com
 * `redes.confirmacao_ligada` ligado, as quatro exportacoes barram quem nao tem 2FA e pedem a
 * confirmacao aberta por segundo fator (codigo do app ou de recuperacao, nunca a senha) de quem
 * tem — mesmo com `CONFIRMACAO_IDENTIDADE_MODO=desligado`, que e como a suite roda.
 */
class ExportacaoExigeDoisFatoresTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const MENSAGEM = 'Sua rede pede o código do celular para esta ação. Configure a verificação em duas etapas no Meu Perfil.';

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $usuario;

    private Conta $conta;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();

        // Explicito (a suite ja roda assim): a barreira tem de funcionar — e a tela de
        // confirmacao tem de aceitar o codigo — com a confirmacao das rotas criticas desligada.
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->usuario] = $this->criarRedeAutenticada();
        $this->conta = Conta::where('empresa_id', $this->empresa->id)->where('eh_caixa_padrao', true)->firstOrFail();
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    private function exigirNaRede(Rede $rede, bool $exigir = true): void
    {
        $rede->forceFill(['confirmacao_ligada' => $exigir, 'confirmacao_metodo' => 'so_codigo', 'confirmacao_exportacoes' => true])->save();

        // O usuario logado e a mesma instancia em todas as requisicoes do teste: sem isso ele
        // continuaria lendo a rede que carregou antes da mudanca.
        $this->usuario->unsetRelation('rede');
    }

    private function exportarExtrato(): TestResponse
    {
        return $this->post(route('contas.exportar', $this->conta), [
            'de' => '2026-07-01',
            'ate' => '2026-07-31',
            'formato' => 'csv',
        ]);
    }

    private function exportacaoPronta(): Exportacao
    {
        Storage::fake('r2');
        Storage::disk('r2')->put('exportacoes/teste.csv', "Data;Tipo\n");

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
            'caminho' => 'exportacoes/teste.csv',
            'nome_arquivo' => 'extrato.csv',
        ]);
    }

    private function urlBaixar(Exportacao $exportacao): string
    {
        return route('contas.exportacoes.baixar', ['conta' => $this->conta, 'exportacao' => $exportacao]);
    }

    /** @return array{de: string, ate: string, formato: string} */
    private function periodoDaAuditoria(): array
    {
        $ontem = now('America/Sao_Paulo')->subDay()->toDateString();

        return ['de' => $ontem, 'ate' => $ontem, 'formato' => 'csv'];
    }

    private function confirmarCom(string $valor): TestResponse
    {
        return $this->post(route('identidade.confirmar.enviar'), ['valor' => $valor]);
    }

    private function nenhumaExportacaoDaAuditoriaNaTrilha(): void
    {
        $this->assertFalse(Activity::where('log_name', 'exportacoes')->exists(), 'Exportação barrada não pode ir para a trilha.');
    }

    // ── Sem 2FA: nao exporta ─────────────────────────────────────────────

    public function test_sem_2fa_nao_exporta_o_extrato(): void
    {
        $this->exigirNaRede($this->rede);

        $this->exportarExtrato()->assertRedirect(route('seguranca.exige-2fa'));

        $this->assertSame(0, Exportacao::count());
        Bus::assertNothingDispatched();
    }

    public function test_sem_2fa_nao_baixa_exportacao_do_extrato(): void
    {
        $exportacao = $this->exportacaoPronta();
        $this->exigirNaRede($this->rede);

        $this->get($this->urlBaixar($exportacao))->assertRedirect(route('seguranca.exige-2fa'));
    }

    public function test_admin_sem_2fa_nao_exporta_a_auditoria(): void
    {
        $this->exigirNaRede($this->rede);

        $this->get(route('auditoria.exportar', $this->periodoDaAuditoria()))
            ->assertRedirect(route('seguranca.exige-2fa'));

        $this->nenhumaExportacaoDaAuditoriaNaTrilha();
    }

    public function test_admin_sem_2fa_nao_gera_o_pdf_da_auditoria(): void
    {
        $this->exigirNaRede($this->rede);

        $periodo = $this->periodoDaAuditoria();

        $this->get(route('auditoria.pdf', ['de' => $periodo['de'], 'ate' => $periodo['ate']]))
            ->assertRedirect(route('seguranca.exige-2fa'));

        $this->nenhumaExportacaoDaAuditoriaNaTrilha();
    }

    public function test_pedido_json_bloqueado_recebe_403(): void
    {
        $exportacao = $this->exportacaoPronta();
        $this->exigirNaRede($this->rede);

        $this->postJson(route('contas.exportar', $this->conta), ['de' => '2026-07-01', 'ate' => '2026-07-31', 'formato' => 'csv'])
            ->assertForbidden()
            ->assertExactJson(['message' => self::MENSAGEM, 'exige_2fa' => true, 'perfil_url' => route('perfil.index', ['aba' => 'seguranca'])]);

        // As outras tres exportacoes respondem igual.
        foreach ([$this->urlBaixar($exportacao), route('auditoria.exportar', $this->periodoDaAuditoria()), route('auditoria.pdf', $this->periodoDaAuditoria())] as $url) {
            $this->getJson($url)->assertForbidden()->assertExactJson(['message' => self::MENSAGEM, 'exige_2fa' => true, 'perfil_url' => route('perfil.index', ['aba' => 'seguranca'])]);
        }

        $this->assertSame(1, Exportacao::count(), 'Só a exportação criada no preparo do teste.');
    }

    public function test_vale_para_quem_nao_e_admin(): void
    {
        $perfil = $this->garantirRole('Financeiro', $this->rede);
        $perfil->givePermissionTo('conta.ver');
        $comum = $this->criarUsuarioComum($this->rede, $this->empresa, 'Financeiro');
        $this->rede->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $this->actingAs($comum);

        $this->exportarExtrato()->assertRedirect(route('seguranca.exige-2fa'));

        $this->assertSame(0, Exportacao::count());
    }

    // ── Com 2FA: so a confirmacao aberta por segundo fator libera ────────

    public function test_com_2fa_pede_confirmacao_mesmo_com_a_confirmacao_desligada(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);
        $this->ativarDoisFatores($this->usuario);
        $this->exigirNaRede($this->rede);

        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(0, Exportacao::count());

        // JSON: a mesma resposta da confirmacao de identidade (423 com o endereco da tela).
        $this->postJson(route('contas.exportar', $this->conta), ['de' => '2026-07-01', 'ate' => '2026-07-31', 'formato' => 'csv'])
            ->assertStatus(423)
            ->assertJson(['confirmar_url' => route('identidade.confirmar')]);

        // A tela para onde a barreira manda continua de pe com a confirmacao desligada, pedindo o codigo.
        $this->get(route('identidade.confirmar'))->assertOk()->assertSee('data-codigo-verificacao', false);
    }

    public function test_download_barrado_volta_para_a_pagina_de_onde_veio(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->exigirNaRede($this->rede);

        $this->from(route('auditoria.index'))
            ->get(route('auditoria.exportar', $this->periodoDaAuditoria()))
            ->assertRedirect(route('identidade.confirmar'))
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_DESTINO, route('auditoria.index'))
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_DESTINO_REPETIR, true);

        $this->nenhumaExportacaoDaAuditoriaNaTrilha();
    }

    public function test_janela_aberta_com_codigo_do_app_libera(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->exigirNaRede($this->rede);

        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->confirmarCom($this->codigoAtual($this->usuario))
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR, 'codigo');

        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));
        $this->assertSame(1, Exportacao::count());
    }

    public function test_janela_aberta_com_codigo_de_recuperacao_libera(): void
    {
        $codigos = $this->ativarDoisFatores($this->usuario);
        $exportacao = $this->exportacaoPronta();
        $this->exigirNaRede($this->rede);

        $this->get($this->urlBaixar($exportacao))->assertRedirect(route('identidade.confirmar'));
        $this->confirmarCom($codigos[0])
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR, 'recuperacao');

        $this->get($this->urlBaixar($exportacao))->assertOk()->assertDownload('extrato.csv');
    }

    public function test_janela_aberta_com_senha_antes_de_ligar_o_2fa_nao_libera(): void
    {
        $this->exigirNaRede($this->rede);

        $this->confirmarCom('password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR, 'senha');
        $this->ativarDoisFatores($this->usuario);

        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(0, Exportacao::count());
    }

    public function test_janela_sem_o_metodo_registrado_nao_libera(): void
    {
        // Sessao aberta antes desta versao: so a hora da confirmacao, sem dizer como foi aberta.
        $this->ativarDoisFatores($this->usuario);
        $this->exigirNaRede($this->rede);
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp]);

        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(0, Exportacao::count());
    }

    public function test_confirmacao_exigida_por_risco_derruba_a_janela_do_codigo(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->exigirNaRede($this->rede);
        $this->confirmarCom($this->codigoAtual($this->usuario))->assertSessionHasNoErrors();

        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);

        $this->exportarExtrato()->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(0, Exportacao::count());
    }

    // ── Exigencia desligada ou de outra rede: tudo como hoje ─────────────

    public function test_sem_a_exigencia_tudo_como_hoje(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);

        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));

        $this->assertSame(1, Exportacao::count());
    }

    public function test_sem_a_exigencia_a_janela_aberta_com_senha_continua_valendo(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);

        $this->confirmarCom('password')->assertSessionHasNoErrors();
        $this->ativarDoisFatores($this->usuario);

        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));
        $this->assertSame(1, Exportacao::count());
    }

    public function test_exigencia_de_outra_rede_nao_afeta(): void
    {
        $outra = $this->criarRede('B');
        $outra['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();

        $this->exportarExtrato()->assertRedirect(route('contas.extrato', ['conta' => $this->conta]));

        $this->assertSame(1, Exportacao::count());
        $this->assertFalse($this->rede->refresh()->confirmacao_ligada);
    }

    // ── Tela de bloqueio ────────────────────────────────────────────────

    public function test_tela_de_bloqueio_mostra_o_caminho(): void
    {
        $this->get(route('seguranca.exige-2fa'))
            ->assertOk()
            ->assertSee('Sua rede pede o código do celular para esta ação')
            ->assertSee('Para continuar, configure a verificação em duas etapas na sua conta.')
            ->assertSee('Configurar agora')
            ->assertSee(route('perfil.index', ['aba' => 'seguranca']), false)
            ->assertSee('Voltar');
    }

    public function test_voltar_leva_para_a_pagina_anterior_do_proprio_site(): void
    {
        $this->from(route('auditoria.index'))
            ->get(route('seguranca.exige-2fa'))
            ->assertOk()
            ->assertSee('href="'.route('auditoria.index').'"', false);
    }

    public function test_voltar_nao_leva_de_volta_ao_download_barrado(): void
    {
        // `from()` grava a pagina anterior so na sessao (sem cabecalho Referer): e o caso de quem chega
        // sem Referer e cuja pagina anterior e o proprio download barrado.
        $this->from(route('auditoria.exportar', $this->periodoDaAuditoria()))
            ->get(route('seguranca.exige-2fa'))
            ->assertOk()
            ->assertSee('<a href="'.route('dashboard').'" class="btn btn-light">', false);
    }

    public function test_voltar_nunca_leva_para_outro_site(): void
    {
        $this->withHeader('referer', 'https://outro-site.exemplo.test/pagina')
            ->get(route('seguranca.exige-2fa'))
            ->assertOk()
            ->assertDontSee('outro-site.exemplo.test', false)
            ->assertSee('href="'.route('dashboard').'"', false);
    }

    public function test_tela_de_bloqueio_exige_login(): void
    {
        $this->app['auth']->forgetGuards();

        $this->get(route('seguranca.exige-2fa'))->assertRedirect(route('login'));
    }
}
