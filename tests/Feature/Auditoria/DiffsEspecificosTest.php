<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{FormatoExportacao, StatusCaixa};
use App\Enums\StatusExportacao;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Conta\Models\Conta;
use App\Modules\Conta\Services\ExportacaoService;
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Storage};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Registros manuais com diff legivel (log `alteracoes` / `exportacoes`): perfil de acesso,
 * perfil do usuario, caixa reaberto e exportacao do extrato.
 */
class DiffsEspecificosTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @return Collection<int, Atividade> */
    private function linhas(string $log, ?string $descricao = null)
    {
        return Atividade::withoutGlobalScopes()->where('log_name', $log)
            ->when($descricao, fn ($q) => $q->where('description', $descricao))->orderBy('id')->get();
    }

    // ── Perfil de acesso ──────────────────────────────────────────────────

    public function test_criar_perfil_registra_nome_e_permissoes(): void
    {
        $a = $this->criarRedeAutenticada();

        $perfil = app(PerfilAcessoService::class)->criar($a['rede']->id, 'Recepcao', ['cliente.ver', 'cliente.criar']);

        $linhas = $this->linhas('alteracoes', 'Criou o perfil de acesso');
        $this->assertCount(1, $linhas);
        $linha = $linhas->first();
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($perfil->id, $linha->subject_id);
        $this->assertSame('Recepcao', $linha->properties['nome']);
        $this->assertEqualsCanonicalizing(['cliente.ver', 'cliente.criar'], $linha->properties['permissoes']);
    }

    public function test_atualizar_perfil_registra_nome_antes_depois_e_permissoes_adicionadas_e_removidas(): void
    {
        $a = $this->criarRedeAutenticada();
        $service = app(PerfilAcessoService::class);
        $perfil = $service->criar($a['rede']->id, 'Recepcao', ['cliente.ver', 'cliente.criar']);

        $service->atualizar($perfil, 'Atendimento', ['cliente.ver', 'servico.ver']);

        $linha = $this->linhas('alteracoes', 'Alterou o perfil de acesso')->sole();
        $this->assertSame(['antes' => 'Recepcao', 'depois' => 'Atendimento'], $linha->properties['nome']);
        $this->assertSame(['servico.ver'], $linha->properties['permissoes_adicionadas']);
        $this->assertSame(['cliente.criar'], $linha->properties['permissoes_removidas']);
        $this->assertSame($a['rede']->id, $linha->rede_id);
    }

    public function test_atualizar_perfil_sem_mudanca_nao_registra(): void
    {
        $a = $this->criarRedeAutenticada();
        $service = app(PerfilAcessoService::class);
        $perfil = $service->criar($a['rede']->id, 'Recepcao', ['cliente.ver']);

        $service->atualizar($perfil, 'Recepcao', ['cliente.ver']);

        $this->assertCount(0, $this->linhas('alteracoes', 'Alterou o perfil de acesso'));
    }

    public function test_excluir_perfil_registra_nome_e_permissoes_que_tinha(): void
    {
        $a = $this->criarRedeAutenticada();
        $service = app(PerfilAcessoService::class);
        $perfil = $service->criar($a['rede']->id, 'Recepcao', ['cliente.ver']);

        $service->excluir($perfil);

        $linha = $this->linhas('alteracoes', 'Excluiu o perfil de acesso')->sole();
        $this->assertSame('Recepcao', $linha->properties['nome']);
        $this->assertSame(['cliente.ver'], $linha->properties['permissoes']);
        $this->assertSame($a['rede']->id, $linha->rede_id);
    }

    // ── Perfil do usuario ─────────────────────────────────────────────────

    public function test_mudar_o_perfil_do_usuario_registra_antes_e_depois(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->garantirRole('Recepcao', $a['rede']);
        $this->garantirRole('Gerente', $a['rede']);
        $usuario = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');

        $this->put(route('usuarios.update', $usuario), [
            'nome' => $usuario->nome,
            'email' => $usuario->email,
            'papel' => 'Gerente',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect();

        $linha = $this->linhas('alteracoes', 'Alterou o perfil do usuário')->sole();
        $this->assertSame($usuario->id, $linha->subject_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame(['antes' => 'Recepcao', 'depois' => 'Gerente'], $linha->properties['perfil']);
        $this->assertSame($a['rede']->id, $linha->rede_id);
    }

    public function test_editar_usuario_sem_mudar_o_perfil_nao_registra_troca_de_perfil(): void
    {
        $a = $this->criarRedeAutenticada();
        $usuario = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');

        $this->put(route('usuarios.update', $usuario), [
            'nome' => 'Outro nome',
            'email' => $usuario->email,
            'papel' => 'Recepcao',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect();

        $this->assertCount(0, $this->linhas('alteracoes', 'Alterou o perfil do usuário'));
    }

    public function test_criar_usuario_registra_o_perfil_atribuido(): void
    {
        $a = $this->criarRedeAutenticada();
        $this->garantirRole('Recepcao', $a['rede']);

        $this->post(route('usuarios.store'), [
            'nome' => 'Novo',
            'email' => 'novo-perfil@teste.com',
            'password' => 'senha-forte-123',
            'papel' => 'Recepcao',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect();

        $linha = $this->linhas('alteracoes', 'Atribuiu o perfil ao usuário')->sole();
        $this->assertSame(['antes' => null, 'depois' => 'Recepcao'], $linha->properties['perfil']);
        $this->assertSame($a['rede']->id, $linha->rede_id);
    }

    // ── Caixa reaberto ────────────────────────────────────────────────────

    public function test_reabrir_caixa_gera_uma_unica_linha_com_o_motivo(): void
    {
        $a = $this->criarRedeAutenticada();
        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, today()->toDateString());
        $service->fechar($caixa, 100.00);
        $antes = (int) Atividade::withoutGlobalScopes()->max('id');

        $service->reabrir($caixa->fresh(), 'Erro de lancamento no fechamento');

        $novas = Atividade::withoutGlobalScopes()->where('id', '>', $antes)->get();
        $this->assertCount(1, $novas, 'Reabrir o caixa deve gerar exatamente uma linha na trilha.');
        $linha = $novas->first();
        $this->assertSame('Caixa reaberto', $linha->description);
        $this->assertSame('alteracoes', $linha->log_name, 'Sem categoria a reabertura sumiria do filtro do relatorio.');
        $this->assertSame('Erro de lancamento no fechamento', $linha->properties['motivo']);
        $this->assertSame($caixa->id, $linha->subject_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame(StatusCaixa::Aberto, $caixa->fresh()->status);
    }

    public function test_reabrir_caixa_reativa_o_log_automatico_depois(): void
    {
        $this->criarRedeAutenticada();
        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, today()->toDateString());
        $service->fechar($caixa, 100.00);
        $service->reabrir($caixa->fresh(), 'Erro de lancamento no fechamento');
        $antes = (int) Atividade::withoutGlobalScopes()->max('id');

        $caixa->fresh()->update(['observacao' => 'nova observacao']);

        $this->assertSame($antes + 1, (int) Atividade::withoutGlobalScopes()->max('id'));
    }

    // ── Exportacao do extrato ─────────────────────────────────────────────

    public function test_solicitar_exportacao_do_extrato_registra_conta_periodo_e_formato(): void
    {
        Bus::fake();
        $a = $this->criarRedeAutenticada();
        $conta = Conta::where('empresa_id', $a['empresa']->id)->where('eh_caixa_padrao', true)->firstOrFail();

        app(ExportacaoService::class)->solicitar($conta, FormatoExportacao::Csv, '2026-07-01', '2026-07-31', $a['usuario']->id);

        // A descricao e a constante compartilhada com quem le; os detalhes vao nas propriedades.
        $linha = $this->linhas('exportacoes')->sole();
        $this->assertSame(DescricaoAtividade::ExportouExtrato->value, $linha->description);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['empresa']->id, $linha->empresa_id);
        $this->assertSame($conta->id, $linha->properties['conta_id']);
        $this->assertSame('01/07/2026', $linha->properties['periodo_inicio']);
        $this->assertSame('31/07/2026', $linha->properties['periodo_fim']);
        $this->assertSame('csv', $linha->properties['formato']);
    }

    public function test_baixar_exportacao_com_arquivo_ausente_nao_registra_o_download(): void
    {
        Storage::fake('r2');
        Bus::fake();
        $a = $this->criarRedeAutenticada();
        $conta = Conta::where('empresa_id', $a['empresa']->id)->where('eh_caixa_padrao', true)->firstOrFail();
        $exportacao = app(ExportacaoService::class)->solicitar($conta, FormatoExportacao::Xlsx, '2026-07-01', '2026-07-31', $a['usuario']->id);
        $exportacao->forceFill(['status' => StatusExportacao::Pronto, 'disco' => 'r2', 'caminho' => 'exportacoes/sumiu.xlsx'])->save();

        $this->get(route('contas.exportacoes.baixar', ['conta' => $conta, 'exportacao' => $exportacao]))->assertNotFound();

        $this->assertCount(0, $this->linhas('exportacoes', DescricaoAtividade::BaixouExtrato->value));
    }

    public function test_reabrir_caixa_respeita_o_log_desligado_na_instancia(): void
    {
        $this->criarRedeAutenticada();
        $service = app(CaixaService::class);
        $caixa = $service->abrir(100.00, today()->toDateString());
        $service->fechar($caixa, 100.00);
        $caixa = $caixa->fresh()->disableLogging();

        $service->reabrir($caixa, 'Erro de lancamento no fechamento');

        $this->assertFalse($caixa->enableLoggingModelsEvents, 'Nao reativa um log que ja estava desligado.');
    }

    public function test_baixar_exportacao_registra_o_download(): void
    {
        Storage::fake('r2');
        Bus::fake();
        $a = $this->criarRedeAutenticada();
        $conta = Conta::where('empresa_id', $a['empresa']->id)->where('eh_caixa_padrao', true)->firstOrFail();
        $exportacao = app(ExportacaoService::class)->solicitar($conta, FormatoExportacao::Xlsx, '2026-07-01', '2026-07-31', $a['usuario']->id);
        $exportacao->forceFill(['status' => StatusExportacao::Pronto, 'disco' => 'r2', 'caminho' => 'exportacoes/x.xlsx'])->save();
        Storage::disk('r2')->put('exportacoes/x.xlsx', 'x');

        $this->get(route('contas.exportacoes.baixar', ['conta' => $conta, 'exportacao' => $exportacao]))->assertOk();

        $linha = $this->linhas('exportacoes', DescricaoAtividade::BaixouExtrato->value)->sole();
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($conta->id, $linha->properties['conta_id']);
        $this->assertSame('xlsx', $linha->properties['formato']);
    }
}
