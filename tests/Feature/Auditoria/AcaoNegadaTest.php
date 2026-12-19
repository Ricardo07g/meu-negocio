<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Auditoria\Support\RegistroDeNegacoes;
use App\Modules\Produto\Models\Produto;
use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\ProdutoFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Gate, Route};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Um 403 por Policy/Gate de quem esta logado deixa rastro na trilha: o fato, a rota e o alvo —
 * nunca o payload. 404, visitante, 403 generico e plano nao entram.
 */
class AcaoNegadaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $a;

    private Usuario $colega;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->a = $this->criarRedeAutenticada();
        $this->colega = $this->criarUsuarioComum($this->a['rede'], $this->a['empresa'], 'Recepcao');
        $this->colega->forceFill(['nome' => 'Colega Teste'])->saveQuietly();
        $this->colega->refresh();

        Route::middleware('web')->group(function (): void {
            Route::get('/_teste/generico', fn () => abort(403));
            Route::get('/_teste/gate', function () {
                Gate::authorize('nao-existe-permissao');

                return 'ok';
            });
        });
    }

    private function negadas(): Collection
    {
        return Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::AcaoNegada->value)->orderBy('id')->get();
    }

    private function produto(?int $redeId = null): Produto
    {
        return ProdutoFactory::new()->create(['rede_id' => $redeId ?? $this->a['rede']->id, 'nome' => 'Produto exemplo']);
    }

    public function test_excluir_sem_permissao_grava_a_tentativa_e_continua_403(): void
    {
        $produto = $this->produto();
        $this->actingAs($this->colega);

        $this->delete(route('produtos.destroy', $produto))->assertForbidden();

        $linha = $this->negadas()->sole();
        $this->assertSame(CategoriaAuditoria::Acessos->value, $linha->log_name);
        $this->assertSame($this->colega->id, (int) $linha->causer_id);
        $this->assertSame($produto->id, (int) $linha->subject_id);
        $this->assertSame((int) $this->a['rede']->id, (int) $linha->rede_id);
        $this->assertSame(['rota' => 'produtos.destroy', 'metodo' => 'DELETE'], $linha->properties->only(['rota', 'metodo'])->all());
        $this->assertSame(1, Produto::count());
    }

    public function test_criar_sem_permissao_grava_e_nunca_guarda_o_payload(): void
    {
        $this->actingAs($this->colega);

        $this->post(route('produtos.store'), ['nome' => 'Segredo-do-payload', 'senha' => 'abc123'])->assertForbidden();

        $linha = $this->negadas()->sole();
        $this->assertSame('POST', $linha->properties['metodo']);
        $json = json_encode($linha->properties);
        $this->assertStringNotContainsString('Segredo-do-payload', $json);
        $this->assertStringNotContainsString('abc123', $json);
        $this->assertStringNotContainsString('unauthorized', mb_strtolower($json), 'Nem a mensagem da excecao.');
        $this->assertEqualsCanonicalizing(['rota', 'metodo'], array_keys($linha->properties->except('request_id')->all()));
    }

    public function test_get_negado_tambem_grava(): void
    {
        $this->actingAs($this->colega);

        $this->get(route('auditoria.index'))->assertForbidden();

        $linha = $this->negadas()->sole();
        $this->assertNull($linha->subject_id);
        $this->assertSame('auditoria.index', $linha->properties['rota']);
        $this->assertSame('GET', $linha->properties['metodo']);
    }

    public function test_a_resposta_continua_403_em_html_e_em_json(): void
    {
        $produto = $this->produto();
        $this->actingAs($this->colega);

        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->deleteJson(route('produtos.destroy', $produto))->assertForbidden();
    }

    public function test_registro_de_outra_rede_e_404_e_nao_grava(): void
    {
        $b = $this->criarRede('b');
        $deB = $this->produto($b['rede']->id);
        $this->actingAs($this->colega);

        $this->delete(route('produtos.destroy', $deB->id))->assertNotFound();

        $this->assertCount(0, $this->negadas());
    }

    public function test_403_generico_nao_grava(): void
    {
        $this->actingAs($this->colega);

        $this->get('/_teste/generico')->assertForbidden();

        $this->assertCount(0, $this->negadas());
    }

    public function test_limite_do_plano_nao_grava(): void
    {
        $gratis = $this->criarRede('g', Plano::GRATIS);
        $this->actingAs($gratis['usuario']);

        $resposta = $this->get(route('movimentos-estoque.index'));

        $this->assertNotSame(403, $resposta->getStatusCode(), 'O plano nao e 403: vira aviso no painel.');
        $this->assertCount(0, $this->negadas());
    }

    public function test_visitante_nao_grava(): void
    {
        auth()->logout();

        $this->get('/_teste/gate')->assertForbidden();

        $this->assertCount(0, $this->negadas());
    }

    public function test_usuario_sem_rede_nao_grava(): void
    {
        $this->actingAs(new Usuario(['nome' => 'Sem rede']));

        $this->get('/_teste/gate')->assertForbidden();

        $this->assertCount(0, $this->negadas());
    }

    public function test_a_mesma_tentativa_so_grava_uma_vez_na_janela(): void
    {
        $produto = $this->produto();
        $outro = $this->produto();
        $this->actingAs($this->colega);

        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->assertCount(1, $this->negadas());

        $this->delete(route('produtos.destroy', $outro))->assertForbidden();
        $this->assertCount(2, $this->negadas(), 'Outro alvo e outra tentativa.');

        $this->travel(RegistroDeNegacoes::JANELA_MINUTOS + 1)->minutes();
        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->assertCount(3, $this->negadas(), 'Passada a janela, grava de novo.');
    }

    public function test_cada_pessoa_grava_no_maximo_o_teto_por_hora(): void
    {
        $this->actingAs($this->colega);

        for ($i = 0; $i < RegistroDeNegacoes::TETO_POR_HORA + 5; $i++) {
            $this->delete(route('produtos.destroy', $this->produto()))->assertForbidden();
        }

        $this->assertCount(RegistroDeNegacoes::TETO_POR_HORA, $this->negadas());
    }

    public function test_a_linha_e_da_rede_e_nao_aparece_para_o_admin_de_outra_rede(): void
    {
        $this->actingAs($this->colega);
        $this->get(route('auditoria.index'))->assertForbidden();
        $b = $this->criarRede('b');

        $linha = $this->negadas()->sole();
        $this->assertSame((int) $this->a['rede']->id, (int) $linha->rede_id);
        $this->assertSame((int) $this->a['empresa']->id, (int) $linha->empresa_id, 'A unidade em contexto, como nas outras linhas de acesso.');

        $this->actingAs($b['usuario']);
        $this->assertSame(0, Atividade::where('description', DescricaoAtividade::AcaoNegada->value)->count());
    }

    public function test_aparece_como_ponto_de_atencao_no_resumo_do_dia(): void
    {
        $this->actingAs($this->colega);
        $this->get(route('auditoria.index'))->assertForbidden();

        $dia = now(config('auditoria.fuso'))->format('Y-m-d');
        $resumo = app(AuditoriaService::class)->resumoDoDia($this->a['rede'], $dia, new FiltrosAuditoria);

        $this->assertSame(1, $resumo->pontosPorTipo[TipoPontoDeAtencao::AcaoNegada->value]);
        $this->assertSame([TipoPontoDeAtencao::AcaoNegada], $resumo->pontos->first()->tipos);
        $this->assertSame('Ação negada', TipoPontoDeAtencao::AcaoNegada->label());
        $this->assertSame('danger', TipoPontoDeAtencao::AcaoNegada->cor());
        $this->assertSame('feather-slash', TipoPontoDeAtencao::AcaoNegada->icone());
    }

    public function test_a_frase_diz_quem_tentou_o_que_e_em_qual_registro(): void
    {
        $produto = $this->produto();
        $this->actingAs($this->colega);
        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->get(route('auditoria.index'))->assertForbidden();

        $frases = app(Narrador::class)->narrar($this->negadas()->reverse(), (int) $this->a['rede']->id)->pluck('frase')->all();

        $this->assertSame([
            'Colega Teste tentou abrir a auditoria, sem permissão',
            "Colega Teste tentou excluir o produto 'Produto exemplo', sem permissão",
        ], $frases);
    }

    public function test_falha_ao_gravar_nao_vira_erro_500(): void
    {
        $produto = $this->produto();
        $this->actingAs($this->colega);
        Atividade::creating(function (): void {
            throw new \RuntimeException('banco fora do ar');
        });

        $this->delete(route('produtos.destroy', $produto))->assertForbidden();
        $this->assertCount(0, $this->negadas(), 'A gravacao falhou de verdade; so a resposta sobreviveu.');
    }

    public function test_404_com_cookie_de_manter_conectado_nao_revive_a_sessao_nem_grava_entrada(): void
    {
        Route::middleware('web')->get('/_teste/nao-achou', fn () => abort(404));
        auth()->logout();
        $this->colega->forceFill(['remember_token' => 'token-de-teste'])->saveQuietly();
        $this->app['auth']->forgetGuards();
        $nome = auth()->guard('web')->getRecallerName();
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::Entrou->value)->count());

        $this->withCookie($nome, $this->colega->id.'|token-de-teste|'.$this->colega->getAuthPassword())
            ->get('/_teste/nao-achou')->assertNotFound();

        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::Entrou->value)->count());
        $this->assertCount(0, $this->negadas());
    }

    public function test_rota_desconhecida_com_registro_cita_o_registro_na_frase(): void
    {
        $produto = $this->produto();
        $this->actingAs($this->colega);
        activity('acessos')->causedBy($this->colega)->performedOn($produto)
            ->withProperties(['rota' => 'produtos.duplicar', 'metodo' => 'POST'])->log(DescricaoAtividade::AcaoNegada->value);

        $frase = app(Narrador::class)->narrar($this->negadas(), (int) $this->a['rede']->id)->sole()->frase;

        $this->assertSame("Colega Teste tentou acessar a tela «produtos duplicar» para o produto 'Produto exemplo', sem permissão", $frase);
    }
}
