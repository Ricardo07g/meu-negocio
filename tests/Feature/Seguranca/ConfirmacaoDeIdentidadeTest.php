<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event, Log, Route};
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Confirmacao de identidade (GuardaBot parte 2, fase B): rota critica pede "confirme que
 * e voce", com janela por sessao, limite de tentativas e sem laco de redirecionamento.
 * As rotas criticas aqui sao de teste, registradas no setUp.
 */
class ConfirmacaoDeIdentidadeTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private Usuario $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);

        $grupo = ['web', 'auth', 'auth.session', 'verificar.conta', 'verified:verificacao.aviso', 'verificar.rede', 'exigir.2fa'];

        Route::middleware([...$grupo, 'confirmar.identidade'])->group(function () {
            Route::get('/teste-critico', fn () => 'passou')->name('perfil.teste-critico');
            Route::post('/teste-critico', fn () => 'passou');
        });
        Route::middleware([...$grupo, 'confirmar.identidade:email'])
            ->post('/teste-critico-email', fn () => 'passou');

        $this->usuario = $this->criarRedeAutenticada()['usuario'];
    }

    private function confirmarCom(string $valor)
    {
        return $this->post(route('identidade.confirmar.enviar'), ['valor' => $valor]);
    }

    public function test_rota_critica_sem_confirmacao_leva_para_a_tela(): void
    {
        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
    }

    public function test_json_recebe_423_com_o_endereco_da_confirmacao(): void
    {
        $this->getJson('/teste-critico')
            ->assertStatus(423)
            ->assertJson([
                'message' => 'Confirme sua identidade para continuar.',
                'confirmar_url' => route('identidade.confirmar'),
            ]);
    }

    public function test_confirma_com_senha_e_volta_para_onde_ia(): void
    {
        $this->get('/teste-critico');

        $this->confirmarCom('password')->assertRedirect(url('/teste-critico'));

        $this->get('/teste-critico')->assertOk()->assertSee('passou');
        $this->assertTrue(Activity::where('description', DescricaoAtividade::IdentidadeConfirmada->value)->exists());
    }

    public function test_confirma_com_codigo_do_app(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->get('/teste-critico');

        $this->confirmarCom($this->codigoAtual($this->usuario))->assertRedirect(url('/teste-critico'));

        $this->get('/teste-critico')->assertOk();
    }

    public function test_confirma_com_codigo_de_recuperacao(): void
    {
        $codigos = $this->ativarDoisFatores($this->usuario);
        $this->get('/teste-critico');

        $this->confirmarCom($codigos[0])->assertRedirect(url('/teste-critico'));

        $this->get('/teste-critico')->assertOk();
    }

    public function test_com_2fa_a_senha_nao_confirma(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->get('/teste-critico');

        $this->confirmarCom('password')->assertSessionHasErrors('valor');
    }

    public function test_senha_errada_e_recusada(): void
    {
        $this->get('/teste-critico');

        $this->confirmarCom('errada')->assertSessionHasErrors(['valor' => 'Senha incorreta.']);

        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
        $this->assertTrue(Activity::where('description', DescricaoAtividade::IdentidadeRecusada->value)->exists());
    }

    /** Com 2FA, a senha nao vale ali: o erro fala so do codigo. */
    public function test_codigo_errado_e_recusado(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $this->get('/teste-critico');

        $this->confirmarCom('000000')->assertSessionHasErrors(['valor' => 'Código inválido.']);
        $this->confirmarCom('password')->assertSessionHasErrors(['valor' => 'Código inválido.']);

        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
    }

    /**
     * Codigo certo de um passo de 30 s ja usado (anti-replay): a tela pede para esperar o proximo,
     * mas nao e erro de quem digita — nao anda o contador do bloqueio, nao vai para a trilha como
     * recusa e nao mostra "Restam N" (fica so uma linha no log `seguranca`, com ids).
     */
    public function test_codigo_ja_usado_nao_conta_para_o_bloqueio(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $codigo = $this->codigoAtual($this->usuario);
        $errado = $codigo === '000000' ? '111111' : '000000';
        $confirmacao = app(ConfirmacaoDeIdentidade::class);

        $this->confirmarCom($codigo)->assertSessionHasNoErrors();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);
        $this->confirmarCom($errado)->assertSessionHasErrors('valor');
        $this->assertSame(4, $confirmacao->tentativasRestantes($this->usuario));

        for ($i = 0; $i < 4; $i++) {
            $this->confirmarCom($codigo)->assertSessionHasErrors(['valor' => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO]);
        }

        // A quinta repeticao, seguindo o redirecionamento ate a tela: a mensagem, sem "Restam N".
        $this->from(route('identidade.confirmar'))
            ->followingRedirects()
            ->post(route('identidade.confirmar.enviar'), ['valor' => $codigo])
            ->assertOk()
            ->assertSee('data-codigo-aviso>'.ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO, false)
            ->assertDontSee('Restam')
            ->assertDontSee('Resta 1');

        $this->assertAuthenticated();
        $this->assertFalse($this->usuario->refresh()->estaBloqueado());
        $this->assertSame(4, $confirmacao->tentativasRestantes($this->usuario));
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::IdentidadeRecusada->value)->count());

        // Na proxima visita (sem o aviso do codigo repetido), as tentativas voltam a aparecer.
        $this->get(route('identidade.confirmar'))->assertOk()->assertSee('Restam 4 tentativas.');
    }

    public function test_codigo_ja_usado_deixa_so_a_linha_do_log_de_seguranca(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $codigo = $this->codigoAtual($this->usuario);
        $this->confirmarCom($codigo)->assertSessionHasNoErrors();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);

        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();

        $this->confirmarCom($codigo)->assertSessionHasErrors('valor');

        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $ctx) => is_array($ctx)
            && ($ctx['evento'] ?? null) === 'seguranca.identidade_codigo_ja_usado'
            && array_keys($ctx) === ['evento', 'usuario_id', 'rede_id']
            && $ctx['usuario_id'] === $this->usuario->id
            && ! str_contains((string) json_encode($ctx), $codigo))->once();
        Log::shouldNotHaveReceived('warning', fn ($mensagem, $ctx = []) => ($ctx['evento'] ?? null) === 'seguranca.identidade_recusada');
    }

    public function test_janela_vencida_pede_de_novo(): void
    {
        $this->get('/teste-critico');
        $this->confirmarCom('password');
        $this->get('/teste-critico')->assertOk();

        $this->travel(16)->minutes();

        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
    }

    public function test_estourar_as_tentativas_encerra_a_sessao_e_dispara_o_evento(): void
    {
        Event::fake([ConfirmacaoDeIdentidadeEstourada::class]);
        $this->get('/teste-critico');

        for ($i = 0; $i < 4; $i++) {
            $this->confirmarCom('errada')->assertSessionHasErrors('valor');
        }
        $this->confirmarCom('errada')
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', app(BloqueioDeConta::class)->mensagem($this->usuario->refresh()));
        $this->assertTrue($this->usuario->estaBloqueado());

        $this->assertGuest();
        Event::assertDispatched(
            ConfirmacaoDeIdentidadeEstourada::class,
            fn ($e) => $e->usuarioId === $this->usuario->id && $e->redeId === $this->usuario->rede_id,
        );
    }

    public function test_acao_post_volta_para_a_pagina_anterior_com_aviso_para_repetir(): void
    {
        $this->from('/tela-do-formulario')->post('/teste-critico')->assertRedirect(route('identidade.confirmar'));

        $this->confirmarCom('password')
            ->assertRedirect(url('/tela-do-formulario'))
            ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.');
    }

    public function test_get_em_json_volta_para_a_pagina_que_fez_a_chamada(): void
    {
        // Busca AJAX: voltar para a URL da chamada mostraria JSON cru depois de confirmar.
        $this->from('/tela-com-busca')->getJson('/teste-critico')->assertStatus(423);

        $this->confirmarCom('password')
            ->assertRedirect(url('/tela-com-busca'))
            ->assertSessionMissing('sucesso');
    }

    public function test_voltar_de_tela_protegida_vai_para_o_painel_e_nao_reabre_a_tela(): void
    {
        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));

        $html = $this->get(route('identidade.confirmar'))->getContent();

        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('dashboard'), '#').'"[^>]*><i class="feather-arrow-left me-2" aria-hidden="true"></i>Voltar#', $html);
        $this->assertStringNotContainsString('href="'.url('/teste-critico').'"', $html);
    }

    public function test_voltar_de_acao_vai_para_a_pagina_onde_ela_comecou(): void
    {
        $this->from('/tela-do-formulario')->post('/teste-critico')->assertRedirect(route('identidade.confirmar'));

        $this->get(route('identidade.confirmar'))
            ->assertSee('href="'.url('/tela-do-formulario').'"', false);
    }

    public function test_exigir_pela_api_derruba_a_confirmacao_valida(): void
    {
        $this->get('/teste-critico');
        $this->confirmarCom('password');
        $this->get('/teste-critico')->assertOk();

        // O que `ConfirmacaoDeIdentidade::exigir()` grava na sessao.
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);

        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
        $this->confirmarCom('password');
        $this->get('/teste-critico')->assertOk();
    }

    public function test_modo_desligado_nao_pede(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'desligado']);

        $this->get('/teste-critico')->assertOk()->assertSee('passou');
    }

    public function test_tela_de_confirmacao_nao_exige_confirmacao(): void
    {
        $this->get(route('identidade.confirmar'))->assertOk()->assertSee('Confirme que é você');
    }

    public function test_sem_laco_quando_a_rede_exige_2fa(): void
    {
        $this->usuario->rede->forceFill(['exigir_2fa' => true])->save();

        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
        $this->get(route('identidade.confirmar'))->assertOk();
        $this->confirmarCom('password')->assertRedirect(url('/teste-critico'));
        $this->get('/teste-critico')->assertOk();
    }

    public function test_parametro_de_campo_so_exige_quando_o_valor_muda(): void
    {
        $this->post('/teste-critico-email', ['email' => '  '.strtoupper($this->usuario->email).' '])
            ->assertOk()->assertSee('passou');

        $this->post('/teste-critico-email', ['email' => 'outro@teste.com'])
            ->assertRedirect(route('identidade.confirmar'));
    }

    public function test_sem_2fa_ve_o_incentivo_ao_codigo(): void
    {
        // ADR-0038: quem confirma com a senha (vale 5 min) ve quanto o codigo do celular rende.
        $this->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertSee('Com o código do celular, você fica liberado por 15 minutos.')
            ->assertSee('Configurar no Meu Perfil')
            ->assertSee(route('perfil.index', ['aba' => 'seguranca']), false);
    }

    public function test_admin_com_2fa_nao_ve_o_convite_e_pede_codigo(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $this->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertDontSee('Configurar no Meu Perfil')
            ->assertSee('one-time-code', false);
    }

    public function test_usuario_comum_sem_2fa_tambem_ve_o_incentivo(): void
    {
        // A rede B nasce sem ninguem logado: com o Admin da rede A logado, criar o perfil da
        // rede B e recusado (PerfilAcesso, ADR-0025).
        auth()->logout();
        $ctx = $this->criarRede('b');
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $this->actingAs($comum);
        session(['empresas_atuais' => [$ctx['empresa']->id]]);

        $this->get(route('identidade.confirmar'))->assertOk()->assertSee('Com o código do celular, você fica liberado por 15 minutos.');
    }

    public function test_exige_login(): void
    {
        auth()->logout();

        $this->get(route('identidade.confirmar'))->assertRedirect(route('login'));
        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'x'])->assertRedirect(route('login'));
    }

    public function test_valor_vazio_e_recusado_na_validacao(): void
    {
        $this->confirmarCom('')->assertSessionHasErrors('valor');
    }

    public function test_depois_de_estourar_o_login_e_a_senha_certa_nao_deslogam_de_novo(): void
    {
        Event::fake([ConfirmacaoDeIdentidadeEstourada::class]);
        $this->get('/teste-critico');
        for ($i = 0; $i < 5; $i++) {
            $this->confirmarCom('errada');
        }
        $this->assertGuest();
        Event::assertDispatchedTimes(ConfirmacaoDeIdentidadeEstourada::class, 1);

        // A conta ficou bloqueada: uma sessao aberta antes do bloqueio cai no proximo pedido,
        // sem disparar o evento de novo.
        $this->actingAs($this->usuario);
        $this->get('/teste-critico')->assertRedirect(route('login'));
        $this->assertGuest();
        Event::assertDispatchedTimes(ConfirmacaoDeIdentidadeEstourada::class, 1);

        // Passado o bloqueio, a pessoa entra de novo e confirma com a senha certa.
        $this->travel(11)->minutes();
        $this->actingAs($this->usuario->refresh())
            ->withSession([BloqueioDeConta::CHAVE_AUTENTICADO_EM => now()->getTimestamp()]);
        $this->get('/teste-critico');

        $this->confirmarCom('password')->assertRedirect(url('/teste-critico'));
        $this->assertAuthenticated();
    }

    /**
     * Confirmou de fato: sem erro e a rota critica passa. So o redirect nao prova nada — o
     * `back()` do erro volta para a mesma URL da rota critica.
     */
    private function assertConfirmou(TestResponse $resposta): void
    {
        $resposta->assertSessionHasNoErrors()->assertRedirect(url('/teste-critico'));
        $this->get('/teste-critico')->assertOk()->assertSee('passou');
    }

    /** O cadastro e o login aceitam a senha como foi digitada: a confirmacao tambem. */
    public function test_senha_com_espaco_nas_pontas_confirma(): void
    {
        $this->usuario->forceFill(['password' => Hash::make(' senha com espacos ')])->save();
        $this->get('/teste-critico');

        $this->confirmarCom('senha com espacos')->assertSessionHasErrors('valor');
        $this->assertConfirmou($this->confirmarCom(' senha com espacos '));
    }

    public function test_codigo_do_app_com_espacos_confirma(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $codigo = $this->codigoAtual($this->usuario);
        $this->get('/teste-critico');

        $this->assertConfirmou($this->confirmarCom(' '.substr($codigo, 0, 3).' '.substr($codigo, 3).' '));
    }

    /** O codigo de recuperacao vale sem o hifen e com espaco, como no login: nao gasta tentativa de TOTP. */
    public function test_codigo_de_recuperacao_sem_hifen_ou_com_espaco_confirma(): void
    {
        $codigos = $this->ativarDoisFatores($this->usuario);
        $this->get('/teste-critico');

        $this->assertConfirmou($this->confirmarCom(str_replace('-', '', $codigos[0])));

        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);
        $this->get('/teste-critico');
        $this->assertConfirmou($this->confirmarCom(' '.strtolower(str_replace('-', ' ', $codigos[1])).' '));
    }

    /** O campo principal e so de 6 digitos; letras (codigo de recuperacao) entram pela ajuda. */
    public function test_tela_com_2fa_usa_o_componente_e_a_ajuda(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $html = $this->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertSee('data-codigo-verificacao', false)
            ->assertSee('name="valor"', false)
            ->assertSee('Precisa de ajuda?')
            ->assertSee('name="origem" value="recuperacao"', false)
            ->assertSee('Voltar')
            ->assertDontSee('type="password"', false)
            ->getContent();

        $this->assertSame(2, substr_count($html, 'name="valor"'), 'um campo no componente, outro na recuperacao');
    }

    public function test_tela_sem_2fa_continua_com_senha_e_botao(): void
    {
        $this->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertSee('type="password"', false)
            ->assertSee('Confirmar')
            ->assertDontSee('data-codigo-verificacao', false)
            ->assertDontSee('Precisa de ajuda?');
    }

    public function test_erro_mostra_tentativas_restantes(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $this->confirmarCom('000000');
        $this->followingRedirects()->get(route('identidade.confirmar'))
            ->assertSee('Restam 4 tentativas. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.');
    }

    /** Quem nao tem 2FA confirma com a senha: o mesmo texto das tentativas, sob o campo, numa regiao viva. */
    public function test_senha_errada_mostra_tentativas_restantes_sob_o_campo(): void
    {
        $antes = (string) $this->get(route('identidade.confirmar'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Restam', $antes);
        $this->assertMatchesRegularExpression('/<input type="password"[^>]*aria-describedby="valor-status"/', $antes);

        $html = (string) $this->from(route('identidade.confirmar'))
            ->followingRedirects()
            ->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<input type="password"[^>]*aria-describedby="valor-erro valor-status"[^>]*aria-invalid="true"/', $html);
        $this->assertStringContainsString('<div id="valor-erro" class="invalid-feedback">Senha incorreta.</div>', $html);
        $this->assertMatchesRegularExpression(
            '/<div id="valor-status"[^>]*role="status"[^>]*>\s*Restam 4 tentativas\. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos\.\s*<\/div>/',
            $html,
        );

        for ($i = 0; $i < 3; $i++) {
            $this->confirmarCom('errada');
        }
        $this->get(route('identidade.confirmar'))
            ->assertSee('Resta 1 tentativa. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.');
    }

    public function test_antes_do_primeiro_erro_nao_mostra_restantes(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $this->get(route('identidade.confirmar'))->assertDontSee('Restam')->assertDontSee('Está com dificuldade?');
    }

    public function test_a_partir_do_segundo_erro_a_ajuda_chama_a_atencao(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $this->confirmarCom('000000');
        $this->confirmarCom('000001');

        $this->get(route('identidade.confirmar'))->assertSee('Está com dificuldade? Veja as opções');
    }

    public function test_erro_do_codigo_aparece_no_componente_e_nao_na_ajuda(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $html = $this->from(route('identidade.confirmar'))
            ->followingRedirects()
            ->post(route('identidade.confirmar.enviar'), ['valor' => '000000'])
            ->getContent();

        $this->assertStringContainsString('data-codigo-aviso>Código inválido.', $html);
        $this->assertStringNotContainsString('data-ajuda-erro', $html);
    }

    public function test_erro_do_codigo_de_recuperacao_aparece_na_ajuda_aberta(): void
    {
        $this->ativarDoisFatores($this->usuario);

        $html = $this->from(route('identidade.confirmar'))
            ->followingRedirects()
            ->post(route('identidade.confirmar.enviar'), ['valor' => 'AAAAA-BBBBB', 'origem' => 'recuperacao'])
            ->getContent();

        $this->assertStringContainsString('data-ajuda-erro', $html);
        $this->assertStringContainsString('Código inválido.', $html);
        $this->assertStringNotContainsString('data-codigo-aviso>Código', $html);
        $this->assertStringNotContainsString('AAAAA-BBBBB', $html, 'o valor digitado nunca volta na tela');
    }

    public function test_codigo_com_espaco_confirma(): void
    {
        $this->ativarDoisFatores($this->usuario);
        $codigo = $this->codigoAtual($this->usuario);
        $this->get('/teste-critico');

        $this->assertConfirmou($this->confirmarCom(substr($codigo, 0, 3).' '.substr($codigo, 3)));
    }

    public function test_destino_de_outro_host_nunca_e_seguido(): void
    {
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_DESTINO => 'https://exemplo-externo.test/roubar']);

        $this->confirmarCom('password')->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    }

    public function test_modo_com_espacos_ou_maiusculas_e_respeitado(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => ' Desligado ']);
        $this->get('/teste-critico')->assertOk()->assertSee('passou');

        // Valor desconhecido vale como o padrao (`ativo`): pede a confirmacao.
        config(['seguranca.confirmacao_identidade.modo' => 'qualquer-coisa']);
        $this->get('/teste-critico')->assertRedirect(route('identidade.confirmar'));
    }

    public function test_senha_longa_confirma(): void
    {
        $this->usuario->forceFill(['password' => Hash::make(str_repeat('a', 80))])->save();
        $this->get('/teste-critico');

        $this->assertConfirmou($this->confirmarCom(str_repeat('a', 80)));
    }
}
