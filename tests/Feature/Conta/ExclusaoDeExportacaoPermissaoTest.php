<?php

declare(strict_types=1);

namespace Tests\Feature\Conta;

use App\Enums\{FormatoExportacao, StatusExportacao};
use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Excluir uma exportacao do extrato (DELETE contas/{conta}/exportacoes/{exportacao}) e de quem
 * a gerou ou de quem tem `conta.editar` (ContaPolicy::excluirExportacao). Ver o extrato
 * (`conta.ver`) nao basta para apagar o arquivo de outra pessoa — e o botao Excluir some da
 * tela e do JSON de status (polling) para quem nao pode.
 */
class ExclusaoDeExportacaoPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private function contaGaveta(int $empresaId): Conta
    {
        return Conta::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('eh_caixa_padrao', true)
            ->firstOrFail();
    }

    /** @param array{rede: Rede, empresa: Empresa} $contexto */
    private function criarExportacaoPronta(array $contexto, Conta $conta, Usuario $autor, string $caminho): Exportacao
    {
        Storage::disk('r2')->put($caminho, "Data;Tipo\n");

        return Exportacao::withoutGlobalScopes()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'conta_id' => $conta->id,
            'usuario_id' => $autor->id,
            'formato' => FormatoExportacao::Csv,
            'periodo_inicio' => '2026-07-01',
            'periodo_fim' => '2026-07-31',
            'status' => StatusExportacao::Pronto,
            'disco' => 'r2',
            'caminho' => $caminho,
            'nome_arquivo' => 'extrato.csv',
        ]);
    }

    private function rotaExcluir(Conta $conta, Exportacao $exportacao): string
    {
        return route('contas.exportacoes.excluir', ['conta' => $conta, 'exportacao' => $exportacao]);
    }

    public function test_quem_gerou_a_exportacao_pode_exclui_la_so_com_conta_ver(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRede();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $usuario = $this->entrarComPermissoes($contexto, ['conta.ver']);
        $exportacao = $this->criarExportacaoPronta($contexto, $conta, $usuario, 'exportacoes/minha.csv');

        $this->delete($this->rotaExcluir($conta, $exportacao))->assertRedirect();

        $this->assertDatabaseMissing('exportacoes', ['id' => $exportacao->id]);
        Storage::disk('r2')->assertMissing('exportacoes/minha.csv');
    }

    public function test_quem_so_ve_a_conta_nao_exclui_a_exportacao_de_outra_pessoa(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRede();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $exportacao = $this->criarExportacaoPronta($contexto, $conta, $contexto['usuario'], 'exportacoes/do-admin.csv');
        $this->entrarComPermissoes($contexto, ['conta.ver']);

        $this->delete($this->rotaExcluir($conta, $exportacao))->assertForbidden();

        $this->assertDatabaseHas('exportacoes', ['id' => $exportacao->id]);
        Storage::disk('r2')->assertExists('exportacoes/do-admin.csv');
    }

    public function test_quem_edita_a_conta_exclui_a_exportacao_de_outra_pessoa(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRede();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $exportacao = $this->criarExportacaoPronta($contexto, $conta, $contexto['usuario'], 'exportacoes/do-admin.csv');
        $this->entrarComPermissoes($contexto, ['conta.ver', 'conta.editar']);

        $this->delete($this->rotaExcluir($conta, $exportacao))->assertRedirect();

        $this->assertDatabaseMissing('exportacoes', ['id' => $exportacao->id]);
    }

    public function test_extrato_so_mostra_o_botao_excluir_nas_exportacoes_que_a_pessoa_pode_apagar(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRede();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $usuario = $this->usuarioComPermissoes($contexto, ['conta.ver']);
        $dela = $this->criarExportacaoPronta($contexto, $conta, $usuario, 'exportacoes/dela.csv');
        $doAdmin = $this->criarExportacaoPronta($contexto, $conta, $contexto['usuario'], 'exportacoes/do-admin.csv');

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        // Pelo `action` do form: a URL de excluir e prefixo da de baixar, que continua na tela.
        $this->get(route('contas.extrato', $conta))
            ->assertOk()
            ->assertSee('action="'.$this->rotaExcluir($conta, $dela).'"', false)
            ->assertDontSee('action="'.$this->rotaExcluir($conta, $doAdmin).'"', false);
    }

    public function test_status_do_polling_so_libera_excluir_a_quem_pode(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRede();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $usuario = $this->usuarioComPermissoes($contexto, ['conta.ver']);
        $dela = $this->criarExportacaoPronta($contexto, $conta, $usuario, 'exportacoes/dela.csv');
        $doAdmin = $this->criarExportacaoPronta($contexto, $conta, $contexto['usuario'], 'exportacoes/do-admin.csv');

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        $exportacoes = collect($this->getJson(route('contas.exportacoes.status', $conta))
            ->assertOk()
            ->json('exportacoes'))
            ->keyBy('id');

        $this->assertTrue($exportacoes[$dela->id]['podeExcluir'], 'Quem gerou pode excluir a propria exportacao.');
        $this->assertFalse($exportacoes[$doAdmin->id]['podeExcluir'], 'Sem conta.editar, a exportacao de outra pessoa nao oferece Excluir.');
    }

    public function test_admin_ve_e_usa_o_excluir_em_qualquer_exportacao(): void
    {
        Storage::fake('r2');
        $contexto = $this->criarRedeAutenticada();
        $conta = $this->contaGaveta($contexto['empresa']->id);
        $outra = $this->usuarioComPermissoes($contexto, ['conta.ver']);
        $exportacao = $this->criarExportacaoPronta($contexto, $conta, $outra, 'exportacoes/da-equipe.csv');

        $this->actingAs($contexto['usuario']);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        $this->getJson(route('contas.exportacoes.status', $conta))
            ->assertOk()
            ->assertJsonPath('exportacoes.0.podeExcluir', true);

        $this->delete($this->rotaExcluir($conta, $exportacao))->assertRedirect();
        $this->assertDatabaseMissing('exportacoes', ['id' => $exportacao->id]);
    }
}
