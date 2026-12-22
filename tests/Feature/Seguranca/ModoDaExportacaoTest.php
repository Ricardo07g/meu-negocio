<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Configuracoes\Itens\DoisFatoresParaExportar;
use App\Modules\Seguranca\Enums\{ModoExportacao, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\RedeFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, RateLimiter};
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Seguranca > Configuracoes: como o codigo e pedido para exportar (spec 2026-12-20, secao 6).
 * Mesma exigencia de `alterar`: so o codigo do app, mesmo contador de erros.
 */
class ModoDaExportacaoTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const MSG_FORMATO = 'Digite os 6 números do aplicativo.';

    private const MSG_INVALIDO = 'Código inválido. Confira o horário do celular e tente o código atual do aplicativo.';

    private const MSG_JA_USADO = 'Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos).';

    private const MSG_SEM_2FA = 'Para mudar as configurações de segurança, ative a verificação em duas etapas na sua conta.';

    private const MSG_DESLIGADO = 'Ligue o item antes de escolher como o código é pedido.';

    /** @return array{rede: Rede, usuario: Usuario} Admin com 2FA e o item "exportar" ligado */
    private function adminComItemLigado(bool $ligado = true): array
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);

        if ($ligado) {
            $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        }

        return $contexto;
    }

    private function mudar(string $modo, string $codigo, string $chave = 'dois_fatores_exportar'): TestResponse
    {
        return $this->patchJson(route('seguranca.configuracoes.modo', $chave), ['modo' => $modo, 'codigo' => $codigo]);
    }

    private function codigoErrado(Usuario $usuario): string
    {
        $google2fa = app(Google2FA::class);
        $segredo = (string) $usuario->refresh()->two_factor_secret;
        $passo = $google2fa->getTimestamp();
        $validos = array_map(fn (int $d): string => $google2fa->oathTotp($segredo, $passo + $d), range(-2, 2));

        foreach (['000000', '111111', '222222', '333333', '444444'] as $candidato) {
            if (! in_array($candidato, $validos, true)) {
                return $candidato;
            }
        }

        $this->fail('Nenhum candidato a codigo errado.');
    }

    private function assertModoIntacto(Rede $rede): void
    {
        $this->assertSame(ModoExportacao::Janela, $rede->refresh()->confirmacao_exportacao_modo);
        $this->assertSame(0, Activity::query()->where('description', DescricaoAtividade::ModoDaExportacaoAlterado->value)->count());
    }

    // ── Padrao e mudanca ──────────────────────────────────────────────────

    public function test_modo_padrao_e_a_cada_15_minutos(): void
    {
        $contexto = $this->criarRede();

        $this->assertSame(ModoExportacao::Janela, $contexto['rede']->refresh()->confirmacao_exportacao_modo);
        $this->assertSame('Uma vez a cada 15 minutos', ModoExportacao::Janela->rotulo());
        $this->assertSame('A cada download', ModoExportacao::CadaDownload->rotulo());
    }

    /** Instancia nova (sem reler o banco) ja tem o padrao: o item nao quebra ao ler o modo. */
    public function test_rede_nova_ja_nasce_no_modo_a_cada_15_minutos(): void
    {
        $item = app(DoisFatoresParaExportar::class);
        $nova = new Rede(['nome' => 'Rede nova']);

        $this->assertSame(ModoExportacao::Janela, $nova->confirmacao_exportacao_modo);
        $this->assertSame('janela', $item->modo($nova));
        $this->assertCount(2, $item->oQueMudaAoLigar($nova));

        $criada = RedeFactory::new()->create();
        $this->assertSame(ModoExportacao::Janela, $criada->confirmacao_exportacao_modo);
        $this->assertSame(ModoExportacao::Janela, $criada->refresh()->confirmacao_exportacao_modo);
    }

    public function test_politica_nao_entra_por_mass_assignment(): void
    {
        $rede = $this->criarRede()['rede'];
        $rede->fill(['confirmacao_exportacao_modo' => 'cada_download'])->save();

        $this->assertSame(ModoExportacao::Janela, $rede->refresh()->confirmacao_exportacao_modo);
    }

    public function test_admin_troca_o_modo_com_codigo_valido(): void
    {
        Mail::fake();
        $contexto = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $admin = $contexto['usuario'];
        $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $this->actingAs($admin);
        $this->ativarDoisFatores($admin);

        $this->mudar('cada_download', $this->codigoAtual($admin))
            ->assertOk()
            ->assertSessionHas('sucesso');

        $this->assertSame(ModoExportacao::CadaDownload, $contexto['rede']->refresh()->confirmacao_exportacao_modo);
        $registro = Activity::query()->where('description', DescricaoAtividade::ModoDaExportacaoAlterado->value)->sole();
        $this->assertSame($admin->id, (int) $registro->causer_id);
        $this->assertSame($contexto['rede']->id, (int) $registro->subject_id);
        $this->assertSame('janela', $registro->properties['de']);
        $this->assertSame('cada_download', $registro->properties['para']);

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ExigenciaDoisFatoresExportarAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$outroAdmin->email], $avisados);
    }

    public function test_mesmo_modo_nao_grava_trilha_nem_avisa(): void
    {
        Mail::fake();
        $contexto = $this->adminComItemLigado();
        $this->mudar('janela', $this->codigoAtual($contexto['usuario']))->assertOk();

        $this->assertModoIntacto($contexto['rede']);
        Mail::assertNothingSent();
    }

    // ── Recusas ───────────────────────────────────────────────────────────

    public function test_recusa_sem_2fa_na_conta(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();

        $this->mudar('cada_download', '123456')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => self::MSG_SEM_2FA]);

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_recusa_codigo_errado_com_tentativas_restantes(): void
    {
        $contexto = $this->adminComItemLigado();

        $this->mudar('cada_download', $this->codigoErrado($contexto['usuario']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_INVALIDO])
            ->assertJsonPath('restantes', 4);

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_recusa_codigo_ja_usado(): void
    {
        $contexto = $this->adminComItemLigado();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->mudar('cada_download', $codigo)->assertOk();

        $this->mudar('janela', $codigo)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_JA_USADO])
            ->assertJsonPath('restantes', null);

        $this->assertSame(ModoExportacao::CadaDownload, $contexto['rede']->refresh()->confirmacao_exportacao_modo);
        // Nao e erro de quem digita: o contador do bloqueio nao anda nem a trilha ganha a recusa.
        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($contexto['usuario']));
        $this->assertSame(0, Activity::query()->where('description', DescricaoAtividade::IdentidadeRecusada->value)->count());
    }

    public function test_recusa_codigo_de_recuperacao(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $recuperacao = $this->ativarDoisFatores($contexto['usuario']);
        $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();

        foreach ([$recuperacao[0], str_replace('-', '', $recuperacao[1])] as $codigo) {
            $this->mudar('cada_download', $codigo)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['codigo' => self::MSG_FORMATO]);
        }

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_recusa_senha_no_lugar_do_codigo(): void
    {
        $contexto = $this->adminComItemLigado();

        $this->mudar('cada_download', 'password')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_FORMATO]);

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_recusa_modo_invalido(): void
    {
        $contexto = $this->adminComItemLigado();

        $this->mudar('de_vez_em_quando', $this->codigoAtual($contexto['usuario']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao']);

        $this->assertModoIntacto($contexto['rede']);
        // Recusa de modo nao e erro de codigo: o contador nao anda.
        $this->assertSame(0, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($contexto['usuario'])));
    }

    public function test_recusa_item_desligado(): void
    {
        $contexto = $this->adminComItemLigado(false);

        $this->mudar('cada_download', $this->codigoAtual($contexto['usuario']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => self::MSG_DESLIGADO]);

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_item_sem_modos_da_404(): void
    {
        $contexto = $this->adminComItemLigado();

        $this->mudar('cada_download', $this->codigoAtual($contexto['usuario']), 'dois_fatores_obrigatorio')->assertNotFound();
        $this->mudar('cada_download', $this->codigoAtual($contexto['usuario']), 'nao_existe')->assertNotFound();
    }

    public function test_cinco_erros_de_codigo_bloqueiam_a_conta_e_encerram_a_sessao(): void
    {
        $contexto = $this->adminComItemLigado();
        $errado = $this->codigoErrado($contexto['usuario']);

        for ($i = 0; $i < 4; $i++) {
            $this->mudar('cada_download', $errado)->assertUnprocessable();
        }

        $this->mudar('cada_download', $errado)
            ->assertUnauthorized()
            ->assertJsonPath('encerrada', true);

        $this->assertGuest();
        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_codigo_com_espaco_muda_o_modo(): void
    {
        $contexto = $this->adminComItemLigado();
        $codigo = $this->codigoAtual($contexto['usuario']);

        $this->mudar('cada_download', substr($codigo, 0, 3).' '.substr($codigo, 3))->assertOk();

        $this->assertSame(ModoExportacao::CadaDownload, $contexto['rede']->refresh()->confirmacao_exportacao_modo);
    }

    // ── Alcada e isolamento ───────────────────────────────────────────────

    public function test_quem_nao_e_admin_recebe_403(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $gerente = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');
        $this->ativarDoisFatores($gerente);
        $this->actingAs($gerente);

        $this->mudar('cada_download', $this->codigoAtual($gerente))->assertForbidden();

        $this->assertModoIntacto($contexto['rede']);
    }

    public function test_admin_de_outra_rede_nao_altera(): void
    {
        $b = $this->criarRede('b');
        $b['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $a = $this->criarRede('a');
        $a['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $this->actingAs($a['usuario']);
        $this->ativarDoisFatores($a['usuario']);

        $this->mudar('cada_download', $this->codigoAtual($a['usuario']))->assertOk();

        $this->assertSame(ModoExportacao::CadaDownload, $a['rede']->refresh()->confirmacao_exportacao_modo);
        $this->assertSame(ModoExportacao::Janela, $b['rede']->refresh()->confirmacao_exportacao_modo);
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_tela_mostra_os_modos_e_o_info_dos_tres_estados(): void
    {
        $this->adminComItemLigado();

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Como pedir o código')
            ->assertSee('Uma vez a cada 15 minutos')
            ->assertSee('A cada download')
            ->assertSee('data-modos-seguranca', false)
            ->assertSee('name="modo-dois_fatores_exportar"', false)
            ->assertSee('Desligado: para exportar, o sistema pede a senha ou o código do aplicativo. A confirmação vale por 15 minutos neste navegador.')
            ->assertSee('Ligado — a cada 15 minutos: só o código do aplicativo, nunca a senha. Depois dele, a pessoa exporta à vontade por 15 minutos neste navegador.')
            ->assertSee('Ligado — a cada download: cada download pede um código novo do aplicativo. No extrato, o código é pedido na hora de baixar o arquivo; pedir a exportação não pede.')
            ->assertSee('Vale para extrato de conta (planilha) e relatório de auditoria (planilha e PDF). Com o item ligado, quem não tem a verificação não exporta até configurar no Meu Perfil.');
    }

    /** @return list<string> o que a janela de LIGAR o item mostra (o `data-o-que-muda` da chave) */
    private function janelaDeLigar(): array
    {
        $html = (string) $this->get(route('seguranca.configuracoes'))->assertOk()->getContent();
        preg_match('/<button\b[^>]*data-chave="dois_fatores_exportar"[^>]*>/', $html, $tag);
        $this->assertNotEmpty($tag, 'a chave do item de exportacao');
        preg_match("/data-o-que-muda='([^']*)'/", $tag[0], $valor);

        return json_decode(html_entity_decode($valor[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * A janela de LIGAR nao mente: o item passa a valer no modo gravado da rede (que sobrevive a
     * desligar e ligar), nao nos tres estados. Os tres continuam no (i).
     */
    public function test_janela_de_ligar_mostra_so_o_modo_gravado(): void
    {
        $contexto = $this->adminComItemLigado(false);

        $this->assertSame([
            'Ligado — a cada 15 minutos: só o código do aplicativo, nunca a senha. Depois dele, a pessoa exporta à vontade por 15 minutos neste navegador.',
            'Dá para mudar em “Como pedir o código”.',
        ], $this->janelaDeLigar());

        $contexto['rede']->forceFill(['confirmacao_exportacao_modo' => ModoExportacao::CadaDownload])->save();
        $contexto['usuario']->unsetRelation('rede');

        $janela = $this->janelaDeLigar();
        $this->assertSame([
            'Ligado — a cada download: cada download pede um código novo do aplicativo. No extrato, o código é pedido na hora de baixar o arquivo; pedir a exportação não pede.',
            'Dá para mudar em “Como pedir o código”.',
        ], $janela);
        $this->assertStringNotContainsString('Desligado', implode(' ', $janela));

        // O (i) segue com os tres estados.
        $this->get(route('seguranca.configuracoes'))
            ->assertSee('Desligado: para exportar, o sistema pede a senha ou o código do aplicativo. A confirmação vale por 15 minutos neste navegador.');
    }

    public function test_modo_marcado_na_tela_e_o_da_rede(): void
    {
        $contexto = $this->adminComItemLigado();
        $contexto['rede']->forceFill(['confirmacao_exportacao_modo' => ModoExportacao::CadaDownload])->save();

        $html = (string) $this->get(route('seguranca.configuracoes'))->assertOk()->getContent();

        preg_match_all('/<input type="radio" name="modo-dois_fatores_exportar"[^>]*>/', $html, $radios);
        $this->assertCount(2, $radios[0]);
        $marcado = array_values(array_filter($radios[0], fn (string $tag): bool => str_contains($tag, 'checked')));
        $this->assertCount(1, $marcado);
        $this->assertStringContainsString('value="cada_download"', $marcado[0]);
    }

    public function test_modos_ficam_desabilitados_com_o_item_desligado(): void
    {
        $this->adminComItemLigado(false);

        $resposta = $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Ligue o item para escolher como o código é pedido.');

        preg_match_all('/<input type="radio" name="modo-dois_fatores_exportar"[^>]*>/', (string) $resposta->getContent(), $radios);
        $this->assertCount(2, $radios[0]);
        foreach ($radios[0] as $tag) {
            $this->assertMatchesRegularExpression('/\sdisabled\b/', $tag);
        }
    }

    public function test_modos_ficam_habilitados_com_o_item_ligado(): void
    {
        $this->adminComItemLigado();

        preg_match_all('/<input type="radio" name="modo-dois_fatores_exportar"[^>]*>/', (string) $this->get(route('seguranca.configuracoes'))->getContent(), $radios);
        foreach ($radios[0] as $tag) {
            $this->assertDoesNotMatchRegularExpression('/\sdisabled\b/', $tag);
        }
    }

    public function test_modo_nao_muda_a_nota(): void
    {
        $contexto = $this->adminComItemLigado();

        $antes = (string) $this->get(route('seguranca.configuracoes'))->assertOk()->assertSee('40 de 100 pontos')->getContent();
        $this->mudar('cada_download', $this->codigoAtual($contexto['usuario']))->assertOk();
        $this->get(route('seguranca.configuracoes'))->assertOk()->assertSee('40 de 100 pontos');
        $this->assertNotSame('', $antes);
    }

    public function test_trilha_narra_a_mudanca_de_modo(): void
    {
        $contexto = $this->adminComItemLigado();
        $this->mudar('cada_download', $this->codigoAtual($contexto['usuario']))->assertOk();

        $this->get(route('auditoria.index'))->assertOk()
            ->assertSee('mudou como o código é pedido para exportar');
    }
}
