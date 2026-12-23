<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{ModoExportacao, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, RateLimiter};
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * O item "Confirmacao de identidade" (ADR-0038): ligar, desligar e as quatro escolhas — partes,
 * metodo, validade do codigo e modo da exportacao. Cada mudanca pede o codigo do app, com o mesmo
 * contador de erros das Configuracoes.
 */
class ItemConfirmacaoDaRedeTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const CHAVE = 'dois_fatores_exportar';

    private Rede $rede;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($this->admin);
    }

    private function ligar(): void
    {
        $this->rede->forceFill(['confirmacao_ligada' => true])->save();
        $this->admin->unsetRelation('rede');
    }

    /** O codigo do proximo passo nao repete o anterior (anti-replay): cada mudanca, um codigo novo. */
    private function codigo(): string
    {
        $this->admin->forceFill(['two_factor_ultimo_passo' => null])->save();

        return $this->codigoAtual($this->admin);
    }

    private function codigoErrado(): string
    {
        $google2fa = app(Google2FA::class);
        $segredo = (string) $this->admin->refresh()->two_factor_secret;
        $passo = $google2fa->getTimestamp();
        $validos = array_map(fn (int $d): string => $google2fa->oathTotp($segredo, $passo + $d), range(-2, 2));

        foreach (['000000', '111111', '222222', '333333'] as $candidato) {
            if (! in_array($candidato, $validos, true)) {
                return $candidato;
            }
        }

        $this->fail('Nenhum candidato a codigo errado.');
    }

    /** @param  string|list<string>  $valor */
    private function ajustar(string $ajuste, string|array $valor, ?string $codigo = null): TestResponse
    {
        return $this->patchJson(
            route('seguranca.configuracoes.ajuste', [self::CHAVE, $ajuste]),
            ['valor' => $valor, 'codigo' => $codigo ?? $this->codigo()],
        );
    }

    private function alternar(bool $ativa): TestResponse
    {
        return $this->patchJson(route('seguranca.configuracoes.alterar', self::CHAVE), ['ativa' => $ativa, 'codigo' => $this->codigo()]);
    }

    private function errosContados(): int
    {
        return RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($this->admin));
    }

    // ── Ligar e desligar ──────────────────────────────────────────────────

    public function test_ligar_pela_primeira_vez_usa_os_padroes(): void
    {
        $this->alternar(true)->assertOk();

        $rede = $this->rede->refresh();
        $this->assertTrue($rede->confirmacao_ligada);
        $this->assertTrue($rede->confirmacao_exportacoes);
        $this->assertTrue($rede->confirmacao_contas_admin);
        $this->assertFalse($rede->confirmacao_usuarios);
        $this->assertFalse($rede->confirmacao_perfis);
        $this->assertFalse($rede->confirmacao_descontos);
        $this->assertSame('senha_ou_codigo', $rede->confirmacao_metodo);
        $this->assertSame(15, $rede->confirmacao_minutos);
        $this->assertSame(ModoExportacao::Janela, $rede->confirmacao_exportacao_modo);
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::ConfirmacaoDaRedeLigada->value)->count());
    }

    public function test_desligar_guarda_as_escolhas_e_religar_as_recupera(): void
    {
        $this->ligar();
        $this->ajustar('minutos', '60')->assertOk();
        $this->ajustar('partes', ['usuarios'])->assertOk();

        $this->alternar(false)->assertOk();
        $this->assertFalse($this->rede->refresh()->confirmacao_ligada);
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::ConfirmacaoDaRedeDesligada->value)->count());

        $this->alternar(true)->assertOk();
        $rede = $this->rede->refresh();
        $this->assertSame(60, $rede->confirmacao_minutos);
        $this->assertTrue($rede->confirmacao_usuarios);
        $this->assertFalse($rede->confirmacao_exportacoes);
    }

    // ── As quatro escolhas ────────────────────────────────────────────────

    public function test_partes_mudam_com_o_codigo(): void
    {
        $this->ligar();

        $this->ajustar('partes', ['usuarios', 'perfis'])->assertOk()->assertSessionHas('sucesso');

        $rede = $this->rede->refresh();
        $this->assertFalse($rede->confirmacao_exportacoes);
        $this->assertFalse($rede->confirmacao_contas_admin);
        $this->assertTrue($rede->confirmacao_usuarios);
        $this->assertTrue($rede->confirmacao_perfis);
    }

    public function test_parte_de_desconto_se_liga_e_se_desliga(): void
    {
        $this->ligar();
        $this->assertFalse($this->rede->refresh()->confirmacao_descontos);

        $this->ajustar('partes', ['exportacoes', 'descontos'])->assertOk();
        $this->assertTrue($this->rede->refresh()->confirmacao_descontos);

        $this->ajustar('partes', ['exportacoes'])->assertOk();
        $this->assertFalse($this->rede->refresh()->confirmacao_descontos);
    }

    public function test_metodo_muda_com_o_codigo(): void
    {
        $this->ligar();

        $this->ajustar('metodo', 'so_codigo')->assertOk();

        $this->assertSame('so_codigo', $this->rede->refresh()->confirmacao_metodo);
    }

    public function test_validade_muda_com_o_codigo(): void
    {
        $this->ligar();

        $this->ajustar('minutos', '30')->assertOk();

        $this->assertSame(30, $this->rede->refresh()->confirmacao_minutos);
    }

    public function test_exportacao_a_cada_arquivo_com_so_o_codigo(): void
    {
        $this->ligar();
        $this->ajustar('metodo', 'so_codigo')->assertOk();

        $this->ajustar('exportacao', 'cada_download')->assertOk();

        $this->assertSame(ModoExportacao::CadaDownload, $this->rede->refresh()->confirmacao_exportacao_modo);
    }

    public function test_mesma_escolha_nao_grava_trilha_nem_avisa(): void
    {
        Mail::fake();
        $this->ligar();

        $this->ajustar('minutos', '15')->assertOk()->assertJsonPath('mensagem', 'Confirmação de identidade já estava assim.');

        $this->assertSame(0, Activity::where('description', DescricaoAtividade::AjusteDaConfirmacaoAlterado->value)->count());
        Mail::assertNothingSent();
    }

    // ── Recusas (antes do codigo: nao contam como erro dele) ──────────────

    public function test_recusa_desmarcar_a_ultima_parte(): void
    {
        $this->ligar();

        $this->ajustar('partes', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => 'Marque pelo menos uma parte. Para não pedir em nenhuma, desligue o item.']);

        $this->assertTrue($this->rede->refresh()->confirmacao_exportacoes);
        $this->assertSame(0, $this->errosContados());
    }

    public function test_recusa_cada_arquivo_sem_so_o_codigo(): void
    {
        $this->ligar();

        $this->ajustar('exportacao', 'cada_download')->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => 'Um código a cada arquivo só vale com “Só o código do app” e Exportações marcada.']);

        $this->assertSame(ModoExportacao::Janela, $this->rede->refresh()->confirmacao_exportacao_modo);
    }

    public function test_recusa_cada_arquivo_sem_a_parte_exportacoes(): void
    {
        $this->ligar();
        $this->ajustar('metodo', 'so_codigo')->assertOk();
        $this->ajustar('partes', ['usuarios'])->assertOk();

        $this->ajustar('exportacao', 'cada_download')->assertUnprocessable();
    }

    public function test_voltar_para_senha_ou_codigo_volta_a_exportacao_para_o_tempo(): void
    {
        $this->ligar();
        $this->ajustar('metodo', 'so_codigo')->assertOk();
        $this->ajustar('exportacao', 'cada_download')->assertOk();

        $this->ajustar('metodo', 'senha_ou_codigo')->assertOk();

        $this->assertSame(ModoExportacao::Janela, $this->rede->refresh()->confirmacao_exportacao_modo);
        $linhas = Activity::where('description', DescricaoAtividade::AjusteDaConfirmacaoAlterado->value)->orderBy('id')->get();
        $this->assertSame(['metodo', 'exportacao', 'metodo', 'exportacao'], $linhas->map(fn ($l) => $l->properties['ajuste'])->all());
    }

    public function test_desmarcar_exportacoes_volta_a_exportacao_para_o_tempo(): void
    {
        $this->ligar();
        $this->ajustar('metodo', 'so_codigo')->assertOk();
        $this->ajustar('exportacao', 'cada_download')->assertOk();

        $this->ajustar('partes', ['contas_admin'])->assertOk();

        $this->assertSame(ModoExportacao::Janela, $this->rede->refresh()->confirmacao_exportacao_modo);
    }

    public function test_recusa_escolha_com_o_item_desligado(): void
    {
        $this->ajustar('minutos', '60')->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => 'Ligue a confirmação de identidade antes de mudar as escolhas.']);

        $this->assertSame(15, $this->rede->refresh()->confirmacao_minutos);
        $this->assertSame(0, $this->errosContados());
    }

    public function test_recusa_valor_fora_da_lista(): void
    {
        $this->ligar();

        $this->ajustar('metodo', 'qualquer')->assertUnprocessable();
        $this->ajustar('minutos', '45')->assertUnprocessable();
        $this->ajustar('partes', ['exportacoes', 'tudo'])->assertUnprocessable();
        $this->ajustar('exportacao', ['janela'])->assertUnprocessable();

        $this->assertSame(0, $this->errosContados());
        $this->assertSame(0, Activity::where('description', DescricaoAtividade::AjusteDaConfirmacaoAlterado->value)->count());
    }

    public function test_escolha_desconhecida_ou_item_sem_escolhas_da_404(): void
    {
        $this->ligar();

        $this->patchJson(route('seguranca.configuracoes.ajuste', [self::CHAVE, 'cor']), ['valor' => 'azul', 'codigo' => $this->codigo()])->assertNotFound();
        $this->patchJson(route('seguranca.configuracoes.ajuste', ['senha_forte', 'minutos']), ['valor' => '15', 'codigo' => $this->codigo()])->assertNotFound();
    }

    public function test_item_nao_tem_mais_o_modo_antigo(): void
    {
        $this->ligar();

        $this->patchJson(route('seguranca.configuracoes.modo', self::CHAVE), ['modo' => 'cada_download', 'codigo' => $this->codigo()])->assertNotFound();
    }

    public function test_recusa_sem_2fa_na_conta(): void
    {
        $this->ligar();
        $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->ajustar('minutos', '60', '123456')->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => 'Para mudar as configurações de segurança, ative a verificação em duas etapas na sua conta.']);
    }

    // ── Codigo ────────────────────────────────────────────────────────────

    public function test_codigo_errado_conta_no_bloqueio(): void
    {
        $this->ligar();

        $this->ajustar('minutos', '60', $this->codigoErrado())->assertUnprocessable()->assertJsonPath('restantes', 4);

        $this->assertSame(15, $this->rede->refresh()->confirmacao_minutos);
        $this->assertSame(1, $this->errosContados());
    }

    public function test_codigo_ja_usado_nao_conta(): void
    {
        $this->ligar();
        $codigo = $this->codigo();
        $this->ajustar('minutos', '30', $codigo)->assertOk();

        $this->ajustar('minutos', '60', $codigo)->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => 'Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos).']);

        $this->assertSame(30, $this->rede->refresh()->confirmacao_minutos);
        $this->assertSame(0, $this->errosContados());
    }

    public function test_quinto_erro_bloqueia_a_conta_e_encerra_a_sessao(): void
    {
        $this->ligar();
        $errado = $this->codigoErrado();

        for ($i = 0; $i < 4; $i++) {
            $this->ajustar('minutos', '60', $errado)->assertUnprocessable();
        }

        $this->ajustar('minutos', '60', $errado)->assertUnauthorized()->assertJsonPath('encerrada', true);
        $this->assertGuest();
    }

    // ── Alcada e isolamento ───────────────────────────────────────────────

    public function test_quem_nao_e_admin_recebe_403(): void
    {
        $this->ligar();
        $comum = $this->criarUsuarioComum($this->rede, $this->rede->empresas()->firstOrFail(), 'Recepcao');
        $this->ativarDoisFatores($comum);
        $this->actingAs($comum);

        $this->patchJson(route('seguranca.configuracoes.ajuste', [self::CHAVE, 'minutos']), ['valor' => '60', 'codigo' => $this->codigoAtual($comum)])
            ->assertForbidden();

        $this->assertSame(15, $this->rede->refresh()->confirmacao_minutos);
    }

    public function test_isolamento_a_escolha_vale_so_na_rede_de_quem_muda(): void
    {
        $this->ligar();
        auth()->logout();
        ['rede' => $outra] = $this->criarRede('b');
        $outra->forceFill(['confirmacao_ligada' => true])->save();
        $this->actingAs($this->admin);

        $this->ajustar('minutos', '60')->assertOk();

        $this->assertSame(60, $this->rede->refresh()->confirmacao_minutos);
        $this->assertSame(15, $outra->refresh()->confirmacao_minutos);
    }

    // ── Trilha, aviso e nota ──────────────────────────────────────────────

    public function test_cada_mudanca_tem_linha_com_antes_e_depois_e_aviso_aos_outros_admins(): void
    {
        Mail::fake();
        $outroAdmin = $this->criarUsuarioComum($this->rede, $this->rede->empresas()->firstOrFail(), PerfilAcesso::ADMIN);
        $this->ligar();

        $this->ajustar('partes', ['exportacoes', 'usuarios'])->assertOk();

        $linha = Activity::where('description', DescricaoAtividade::AjusteDaConfirmacaoAlterado->value)->sole();
        $this->assertSame($this->admin->id, (int) $linha->causer_id);
        $this->assertSame($this->rede->id, (int) $linha->subject_id);
        $this->assertSame('partes', $linha->properties['ajuste']);
        $this->assertSame(['exportacoes', 'contas_admin'], $linha->properties['de']);
        $this->assertSame(['exportacoes', 'usuarios'], $linha->properties['para']);

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ConfirmacaoDaRedeAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$outroAdmin->email], $avisados);
    }

    public function test_trilha_narra_ligar_e_mudar(): void
    {
        $this->alternar(true)->assertOk();
        $this->ajustar('minutos', '60')->assertOk();

        $this->get(route('auditoria.index'))->assertOk()
            ->assertSee('ligou a confirmação de identidade')
            ->assertSee('mudou a confirmação de identidade')
            ->assertSee('1 hora');
    }

    public function test_escolhas_nao_mudam_a_nota(): void
    {
        $this->ligar();
        $antes = $this->get(route('seguranca.configuracoes'))->assertOk()->viewData('nota');

        $this->ajustar('partes', ['perfis'])->assertOk();
        $this->ajustar('minutos', '60')->assertOk();

        $this->assertSame($antes, $this->get(route('seguranca.configuracoes'))->assertOk()->viewData('nota'));
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_tela_mostra_as_quatro_escolhas_com_o_item_ligado(): void
    {
        $this->ligar();

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Confirmação de identidade')
            ->assertSee('Onde pedir')
            ->assertSee('Como confirmar')
            ->assertSee('Quanto tempo o código vale')
            ->assertSee('Quanto mais tempo, mais cômodo — e mais tempo para alguém usar um computador que ficou aberto.')
            ->assertSee('data-ajuste="partes"', false)
            ->assertSee('data-ajuste="metodo"', false)
            ->assertSee('data-ajuste="minutos"', false)
            ->assertSee('data-ajuste="exportacao"', false)
            ->assertSee('value="exportacoes" data-rotulo="Exportações"', false)
            ->assertSee('value="descontos" data-rotulo="Aprovação de desconto"', false)
            ->assertSee('Aprovar o desconto que alguém da equipe pediu.');
    }

    public function test_tela_com_o_item_desligado_mostra_as_escolhas_travadas(): void
    {
        $html = (string) $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Ligue o item para escolher onde e como pedir.')
            ->getContent();

        preg_match('/<fieldset[^>]*data-ajuste="minutos".*?<\/fieldset>/s', $html, $bloco);
        $this->assertNotEmpty($bloco);
        $this->assertSame(3, substr_count($bloco[0], 'disabled'));
    }

    public function test_cada_arquivo_aparece_travado_sem_so_o_codigo(): void
    {
        $this->ligar();

        $html = (string) $this->get(route('seguranca.configuracoes'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/value="cada_download"[^>]*disabled/s', $html);
    }
}
