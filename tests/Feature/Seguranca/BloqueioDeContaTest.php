<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, Mudanca};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, TipoAtor, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Auth\Mail\RecuperacaoSenhaMailable;
use App\Modules\Auth\Support\PendenciaDoisFatores;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, ResultadoConfirmacao, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, BloqueioDeConta, ConfirmacaoDeIdentidade, SuspensaoDeConta};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\{Carbon, Str};
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\{Auth, Cache, Exceptions, Hash, Log, Mail, Password, RateLimiter};
use Monolog\Handler\TestHandler;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Bloqueio de conta por 10 minutos (spec 2026-12-20, secao 7.1) — o MECANISMO: a coluna, o
 * servico, a recusa no login, a queda das sessoes abertas, a liberacao ao redefinir a senha e
 * os registros (trilha, log `seguranca` e e-mails). Quem dispara (login, "Confirme que e voce",
 * Configuracoes) chama `BloqueioDeConta::bloquear`; aqui os testes chamam direto.
 */
class BloqueioDeContaTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private function servico(): BloqueioDeConta
    {
        return app(BloqueioDeConta::class);
    }

    private function enviarAvisos(): void
    {
        app(DeferredCallbackCollection::class)->invoke();
    }

    /** A mensagem de quem confirma com o codigo do app (tem 2FA). */
    private function mensagem(string $horario): string
    {
        return "Por segurança, esta conta está bloqueada até as {$horario} por causa de várias tentativas com o código errado. Se não foi você, redefina sua senha.";
    }

    /** A mensagem de quem confirma com a senha (sem 2FA): o bloqueio veio de senhas erradas. */
    private function mensagemSenha(string $horario): string
    {
        return "Por segurança, esta conta está bloqueada até as {$horario} por causa de várias tentativas com a senha errada. Se não foi você, redefina sua senha.";
    }

    /** @return array{0: array{rede: Rede, empresa: Empresa, usuario: Usuario}, 1: Usuario} */
    private function redeComJoana(string $sufixo = 'a'): array
    {
        $ctx = $this->criarRede($sufixo);
        $joana = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $joana->forceFill(['nome' => 'Joana'])->saveQuietly();

        return [$ctx, $joana->fresh()];
    }

    /** O canal `seguranca` de verdade, com um handler de teste (as outras chamadas de Log seguem normais). */
    private function capturarLogDeSeguranca(): TestHandler
    {
        config(['logging.channels.seguranca' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('seguranca');
        $handler = Log::channel('seguranca')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    private function linhaDoBloqueio(): Atividade
    {
        return Atividade::withoutGlobalScopes()
            ->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)
            ->sole();
    }

    // ── Ao bloquear ───────────────────────────────────────────────────────

    public function test_bloquear_grava_trilha_log_e_avisa_pessoa_e_outros_admins(): void
    {
        Mail::fake();
        $log = $this->capturarLogDeSeguranca();
        $a = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Admin');
        $funcionario = $this->criarUsuarioComum($a['rede'], $a['empresa']);
        $b = $this->criarRede('b');
        $bloqueada = $a['usuario'];
        $bloqueada->forceFill(['nome' => 'Maria'])->saveQuietly();

        $this->servico()->bloquear($bloqueada, OrigemDoBloqueio::Confirmacao);
        $this->enviarAvisos();

        // A conta: 10 minutos a partir de agora, gravados no banco.
        $bloqueada->refresh();
        $this->assertTrue($bloqueada->estaBloqueado());
        $this->assertEqualsWithDelta(now()->addMinutes(10)->getTimestamp(), $bloqueada->bloqueado_ate->getTimestamp(), 2);
        $this->assertSame(10, BloqueioDeConta::MINUTOS);
        $this->assertNotContains('bloqueado_ate', $bloqueada->getFillable(), 'coluna de politica fica fora do $fillable');

        // Trilha: linha de acesso da rede, sem autor, com o lugar; nada no diff automatico.
        $linha = $this->linhaDoBloqueio();
        $this->assertSame(CategoriaAuditoria::Acessos->value, $linha->log_name);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($bloqueada->id, (int) $linha->subject_id);
        $this->assertNull($linha->causer_id);
        $this->assertSame('confirmacao', $linha->properties['origem']);
        $this->assertSame(0, Atividade::withoutGlobalScopes()
            ->where('subject_type', (new Usuario)->getMorphClass())
            ->where('subject_id', $bloqueada->id)
            ->where('event', 'updated')
            ->count());

        // Log `seguranca`: so ids e o lugar.
        $registros = array_values(array_filter(
            $log->getRecords(),
            fn ($r) => ($r->context['evento'] ?? null) === 'seguranca.conta_bloqueada',
        ));
        $this->assertCount(1, $registros);
        $this->assertSame([
            'evento' => 'seguranca.conta_bloqueada',
            'usuario_id' => $bloqueada->id,
            'rede_id' => $a['rede']->id,
            'origem' => 'confirmacao',
        ], $registros[0]->context);
        $this->assertStringNotContainsString($bloqueada->email, json_encode($registros[0]->context));

        // E-mails: a pessoa e os OUTROS Admins da mesma rede; ninguem mais.
        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($bloqueada->email)
            && $m->tipo === TipoAviso::ContaBloqueadaPorErros);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($outroAdmin->email)
            && $m->tipo === TipoAviso::ContaDeUsuarioBloqueada
            && ($m->detalhes['usuario'] ?? null) === 'Maria');
        foreach ([$funcionario, $b['usuario']] as $fora) {
            Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($fora->email));
        }
    }

    public function test_bloqueio_de_funcionario_avisa_todos_os_admins_da_rede(): void
    {
        Mail::fake();
        [$a, $joana] = $this->redeComJoana('a');
        $b = $this->criarRede('b');

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $this->enviarAvisos();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($joana->email) && $m->tipo === TipoAviso::ContaBloqueadaPorErros);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($a['usuario']->email)
            && $m->tipo === TipoAviso::ContaDeUsuarioBloqueada
            && ($m->detalhes['usuario'] ?? null) === 'Joana');
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($b['usuario']->email));
    }

    public function test_textos_dos_avisos(): void
    {
        $this->assertSame('Sua conta foi bloqueada por 10 minutos — Meu Negócio', TipoAviso::ContaBloqueadaPorErros->assunto());
        // Genericos: servem a quem errou o codigo do app e a quem (sem 2FA) errou a senha.
        $this->assertSame(
            'Alguém tentou entrar ou confirmar uma ação na sua conta e errou a confirmação 5 vezes (o código do aplicativo ou a senha). A conta ficou bloqueada por 10 minutos. Se não foi você, troque a senha.',
            TipoAviso::ContaBloqueadaPorErros->texto(),
        );
        $this->assertSame('Conta bloqueada por erros na confirmação — Meu Negócio', TipoAviso::ContaDeUsuarioBloqueada->assunto());
        $this->assertSame(
            'Uma conta da sua rede ficou bloqueada por 10 minutos por erros na confirmação (código do aplicativo ou senha). Ela libera sozinha.',
            TipoAviso::ContaDeUsuarioBloqueada->texto(),
        );

        $html = (new AvisoDeSegurancaMailable(TipoAviso::ContaDeUsuarioBloqueada, [
            'usuario' => 'Joana',
            'quando' => '20/12/2026 10:00',
            'link' => 'http://localhost/dashboard',
        ]))->render();
        $this->assertStringContainsString('Joana', $html);
        $this->assertStringContainsString('Ela libera sozinha', $html);
    }

    public function test_avisos_saem_no_maximo_uma_vez_por_hora(): void
    {
        Mail::fake();
        [$a, $joana] = $this->redeComJoana();

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $this->travel(20)->minutes();
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Confirmacao);
        $this->enviarAvisos();

        // Cada bloqueio fica registrado; o e-mail sai uma vez por destinatario.
        $this->assertSame(2, Atividade::withoutGlobalScopes()
            ->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)->count());
        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($joana->email));
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($a['usuario']->email));

        // Passada a hora, o proximo bloqueio volta a avisar.
        $this->travel(41)->minutes();
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Login);
        $this->enviarAvisos();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 4);
    }

    // ── No login ──────────────────────────────────────────────────────────

    /** O app roda em UTC; o horario sai no fuso de Sao Paulo. A conta com 2FA nem chega ao desafio. */
    public function test_senha_certa_durante_o_bloqueio_mostra_o_horario(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Login);

        $resposta = $this->post(route('login'), ['email' => $joana->email, 'password' => 'password']);

        $resposta->assertSessionHasErrors(['email' => $this->mensagem('12:52')]);
        $this->assertNotSame(route('login.dois-fatores'), $resposta->headers->get('Location'));
        $this->assertFalse(session()->has('login.dois_fatores'), 'conta bloqueada nao chega ao desafio');
        $this->assertGuest();
    }

    /** Fim do bloqueio no meio de um minuto: a mensagem nunca promete um horario em que ainda esta bloqueada. */
    public function test_horario_da_mensagem_arredonda_o_minuto_para_cima(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->travelTo(Carbon::parse('2026-12-20 15:42:30', 'UTC'));
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->assertSame($this->mensagemSenha('12:53'), $this->servico()->mensagem($joana->refresh()));
    }

    /** A tela nao mente: quem nao tem 2FA so pode ter errado a senha na confirmacao. */
    public function test_mensagem_do_bloqueio_segue_o_metodo_da_pessoa(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Confirmacao);

        $this->assertSame($this->mensagemSenha('12:52'), $this->servico()->mensagem($joana->refresh()));
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => $this->mensagemSenha('12:52')]);

        $this->ativarDoisFatores($joana);
        $this->assertSame($this->mensagem('12:52'), $this->servico()->mensagem($joana->refresh()));
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => $this->mensagem('12:52')]);
        $this->assertGuest();
    }

    public function test_senha_errada_durante_o_bloqueio_mostra_credenciais_invalidas(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'senha-errada-123'])
            ->assertSessionHasErrors(['email' => 'Credenciais inválidas.']);

        $this->assertStringNotContainsString('bloqueada', implode(' ', session('errors')->get('email')));
        $this->assertGuest();
    }

    public function test_bloqueio_vence_sozinho(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(11)->minutes();
        $this->assertFalse($joana->refresh()->estaBloqueado());

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($joana);
        // E o `verificar.conta` deixa passar.
        $this->get(route('dashboard'))->assertOk();
    }

    /**
     * Pendencia do desafio aberta antes do bloqueio (outro navegador, por exemplo): durante o
     * bloqueio a conta nao recebe codigo nenhum, nem o certo.
     */
    public function test_pendencia_aberta_nao_aceita_codigo_durante_o_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));

        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Confirmacao);

        $this->post(route('login.dois-fatores'), ['codigo' => $this->codigoAtual($joana)])
            ->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::Entrou->value)->count());
    }

    // ── Sessoes abertas ───────────────────────────────────────────────────

    public function test_sessao_aberta_cai_durante_o_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        $this->actingAs($joana)->get(route('dashboard'))->assertOk();

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Configuracoes);

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => $this->mensagemSenha('12:52')]);
        $this->assertGuest();

        // Requisicao JSON (busca AJAX, janela das Configuracoes): 401 com a mensagem.
        $this->actingAs($joana->refresh())
            ->getJson(route('dashboard'))
            ->assertStatus(401)
            ->assertJson(['message' => $this->mensagemSenha('12:52')]);
        $this->assertGuest();
    }

    /**
     * O bloqueio e da conta: a sessao aberta antes dele cai mesmo que nao faca requisicao
     * nenhuma durante os 10 minutos e so volte depois do fim.
     */
    public function test_sessao_aberta_antes_do_bloqueio_cai_mesmo_depois_do_fim(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();

        $this->travel(5)->minutes();
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Confirmacao);
        $this->travel(11)->minutes();
        $this->assertFalse($joana->refresh()->estaBloqueado());

        // Requisicao nova de verdade: o guard le o usuario do banco pela sessao (o teste reaproveita
        // o guard do login, com a instancia de antes do bloqueio).
        $this->app['auth']->forgetGuards();
        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Por segurança, sua sessão foi encerrada. Entre novamente.']);
        $this->assertGuest();
    }

    public function test_login_depois_do_fim_do_bloqueio_segue_valendo(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $this->travel(11)->minutes();

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();

        $this->travel(30)->minutes();
        $this->app['auth']->forgetGuards();
        $this->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($joana);
    }

    /** Sessao de antes desta regra (sem a marca) so pesa para conta que ja foi bloqueada. */
    public function test_sessao_sem_marca_de_conta_nunca_bloqueada_segue(): void
    {
        [, $joana] = $this->redeComJoana();

        $this->actingAs($joana)->get(route('dashboard'))->assertOk();
        $this->assertFalse(session()->has(BloqueioDeConta::CHAVE_AUTENTICADO_EM));
        $this->get(route('dashboard'))->assertOk();
    }

    /** O "manter conectado" de um aparelho que nao foi usado durante o bloqueio tambem cai. */
    public function test_bloquear_derruba_o_manter_conectado(): void
    {
        [, $joana] = $this->redeComJoana();
        $joana->forceFill(['remember_token' => Str::random(60)])->save();
        $tokenAntigo = $joana->remember_token;
        $cookie = Auth::guard('web')->getRecallerName();
        $valor = $joana->id.'|'.$tokenAntigo.'|'.$joana->getAuthPassword();

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->assertNotSame($tokenAntigo, $joana->fresh()->remember_token);
        $this->assertSame(60, strlen((string) $joana->fresh()->remember_token));

        $this->travel(11)->minutes();
        $this->withCookie($cookie, $valor)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * O "manter conectado" tambem e uma entrada: a sessao nova ganha a marca de autenticacao. Sem
     * ela, toda sessao lembrada de uma conta que ja foi bloqueada (e liberada) cairia como "aberta
     * antes do bloqueio".
     */
    public function test_login_lembrado_grava_a_marca_de_autenticacao(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $this->travel(11)->minutes();
        $joana->refresh();
        $this->assertFalse($joana->estaBloqueado());
        $this->assertNotNull($joana->bloqueado_ate, 'conta que ja foi bloqueada');

        $cookie = Auth::guard('web')->getRecallerName();
        $valor = $joana->id.'|'.$joana->remember_token.'|'.$joana->getAuthPassword();

        $this->withCookie($cookie, $valor)->get(route('dashboard'))->assertOk();

        $this->assertAuthenticatedAs($joana);
        $this->assertSame(now()->getTimestamp(), session(BloqueioDeConta::CHAVE_AUTENTICADO_EM));

        // A requisicao seguinte (pela sessao) continua valendo.
        $this->app['auth']->forgetGuards();
        $this->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($joana);
    }

    // ── O bloqueio dura e substitui o contador ────────────────────────────

    public function test_bloqueio_sobrevive_ao_cache_limpo(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        Cache::flush();

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => $this->mensagemSenha('12:52')]);
        $this->assertGuest();
    }

    /**
     * Quem redefine a senha durante o bloqueio e entra nao pode achar o contador da confirmacao
     * esgotado ("aguarde"): o bloqueio substitui o contador.
     */
    public function test_bloquear_zera_o_contador_da_confirmacao(): void
    {
        [, $joana] = $this->redeComJoana();
        $confirmacao = app(ConfirmacaoDeIdentidade::class);
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($joana), 600);
        }
        $this->assertSame(0, $confirmacao->tentativasRestantes($joana));
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(PendenciaDoisFatores::chaveDosErrosDaConta($joana), 600);
        }

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Confirmacao);

        $this->assertSame(5, $confirmacao->tentativasRestantes($joana));
        // O contador do codigo no login tambem: redefinir a senha libera sem deixar um erro de sobra.
        $this->assertSame(0, RateLimiter::attempts(PendenciaDoisFatores::chaveDosErrosDaConta($joana)));
        $requisicao = Request::create('/confirmar-identidade', 'POST');
        $requisicao->setLaravelSession(app('session.store'));
        $this->assertSame(ResultadoConfirmacao::Confirmada, $confirmacao->tentar($requisicao, $joana, 'password'));
    }

    // ── Esqueci minha senha ───────────────────────────────────────────────

    public function test_esqueci_a_senha_durante_o_bloqueio_envia_o_link(): void
    {
        Mail::fake();
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->post(route('senha.solicitar.enviar'), ['email' => $joana->email])
            ->assertSessionHas('link_enviado', true);

        Mail::assertSent(RecuperacaoSenhaMailable::class, fn ($m) => $m->hasTo($joana->email));
    }

    // ── Redefinir a senha ─────────────────────────────────────────────────

    public function test_redefinir_a_senha_libera_na_hora(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $token = Password::broker()->createToken($joana);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $joana->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ])->assertRedirect(route('login'));

        $joana->refresh();
        $this->assertFalse($joana->estaBloqueado());
        $this->assertNull($joana->bloqueado_ate);
        $this->assertTrue(Hash::check('senha-nova-98765', $joana->password));

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'senha-nova-98765'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($joana);
    }

    public function test_liberar_zera_o_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->servico()->liberar($joana);

        $this->assertFalse($joana->estaBloqueado());
        $this->assertNull($joana->fresh()->bloqueado_ate);
    }

    // ── Auditoria ─────────────────────────────────────────────────────────

    public function test_bloqueio_aparece_como_ponto_de_atencao(): void
    {
        [$a, $joana] = $this->redeComJoana('a');
        $b = $this->criarRede('b');

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $resumo = fn (Rede $rede) => app(AuditoriaService::class)
            ->resumoDoDia($rede, now((string) config('auditoria.fuso'))->toDateString(), new FiltrosAuditoria);
        $this->assertSame(1, $resumo($a['rede'])->pontosPorTipo[TipoPontoDeAtencao::EntradaFalha->value]);
        $this->assertSame(0, $resumo($b['rede'])->pontosPorTipo[TipoPontoDeAtencao::EntradaFalha->value]);

        $narrada = app(Narrador::class)->narrar(collect([$this->linhaDoBloqueio()]), (int) $a['rede']->id)->sole();
        $this->assertSame('Conta de Joana bloqueada por 10 minutos por erros no código', $narrada->frase);
        $this->assertSame(TipoAtor::NaoIdentificado, $narrada->tipoAtor);
        $this->assertSame([TipoPontoDeAtencao::EntradaFalha], $narrada->tiposDeAtencao);
        $this->assertSame(
            ['Onde' => [null, 'Login']],
            collect($narrada->mudancas)->mapWithKeys(fn (Mudanca $m) => [$m->campo => [$m->antes, $m->depois]])->all(),
        );

        // No relatorio do Admin da rede; o da outra rede nao ve.
        $this->actingAs($a['usuario'])->get(route('auditoria.index'))
            ->assertOk()
            ->assertSee('Conta de Joana bloqueada por 10 minutos por erros no código');
        $this->actingAs($b['usuario'])->get(route('auditoria.index'))
            ->assertOk()
            ->assertDontSee('Joana');
    }

    public function test_origem_vira_rotulo_legivel(): void
    {
        $this->assertSame('Login', OrigemDoBloqueio::Login->rotulo());
        $this->assertSame('Confirmação de identidade', OrigemDoBloqueio::Confirmacao->rotulo());
        $this->assertSame('Configurações de segurança', OrigemDoBloqueio::Configuracoes->rotulo());
    }

    // ── Falha de envio ────────────────────────────────────────────────────

    public function test_falha_de_envio_nao_derruba(): void
    {
        [, $joana] = $this->redeComJoana();
        Mail::shouldReceive('to')->andThrow(new TransportException('conexão descartada'));

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);
        $this->enviarAvisos();

        $this->assertTrue($joana->fresh()->estaBloqueado());
        $this->linhaDoBloqueio();
    }

    /** O log fica depois da protecao: uma falha dele nao chega a quem chamou (no meio de um logout). */
    public function test_falha_no_log_nao_derruba(): void
    {
        Exceptions::fake();
        Mail::fake();
        [, $joana] = $this->redeComJoana();
        Log::shouldReceive('channel')->andThrow(new \RuntimeException('log fora do ar'));

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->assertTrue($joana->fresh()->estaBloqueado());
        $this->linhaDoBloqueio();
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'log fora do ar');
    }

    /** Falha antes do envio (ao montar os destinatarios, por exemplo) e reportada e nao desfaz o bloqueio. */
    public function test_falha_ao_avisar_e_reportada_e_nao_derruba(): void
    {
        Exceptions::fake();
        [, $joana] = $this->redeComJoana();
        $this->mock(AvisosDeSeguranca::class)
            ->shouldReceive('avisarUsuario')
            ->andThrow(new \RuntimeException('falha ao avisar'));

        $this->servico()->bloquear($joana, OrigemDoBloqueio::Login);

        $this->assertTrue($joana->fresh()->estaBloqueado());
        $this->linhaDoBloqueio();
        Exceptions::assertReported(\RuntimeException::class);
    }

    // ── Gatilhos: login e "Confirme que e voce" (Task 5) ──────────────────

    private function errarNoDesafio(int $vezes, Usuario $usuario): void
    {
        $errado = $this->codigoAtual($usuario) === '000000' ? '111111' : '000000';

        for ($i = 0; $i < $vezes; $i++) {
            $this->post(route('login.dois-fatores'), ['codigo' => $errado]);
        }
    }

    public function test_quinto_erro_no_login_bloqueia(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));
        $this->errarNoDesafio(4, $joana);
        $this->assertFalse($joana->refresh()->estaBloqueado());

        $this->errarNoDesafio(1, $joana);

        $this->assertTrue($joana->refresh()->estaBloqueado());
        $this->assertSame('login', $this->linhaDoBloqueio()->properties['origem']);
        $this->assertGuest();

        // O redirecionamento do 5o erro ja carrega a mensagem do bloqueio.
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => $this->mensagem('12:52')]);
        $this->assertGuest();
    }

    /**
     * Os erros do codigo no login contam tambem por CONTA (5 em 10 min), nao so por pendencia:
     * abrir outra pendencia (outro login, outro navegador) nao recomeca a conta. O 5o erro de
     * qualquer um dos dois bloqueia.
     */
    public function test_erros_do_codigo_no_login_contam_por_conta(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        $credenciais = ['email' => $joana->email, 'password' => 'password'];

        $this->post(route('login'), $credenciais)->assertRedirect(route('login.dois-fatores'));
        $this->errarNoDesafio(3, $joana);

        // Pendencia nova: a tela ja diz o que resta na conta.
        $this->post(route('login'), $credenciais)->assertRedirect(route('login.dois-fatores'));
        $this->get(route('login.dois-fatores'))->assertOk()->assertSee('Restam 2 tentativas.');
        $this->errarNoDesafio(1, $joana);
        $this->assertFalse($joana->refresh()->estaBloqueado());

        $errado = $this->codigoAtual($joana) === '000000' ? '111111' : '000000';
        $this->post(route('login.dois-fatores'), ['codigo' => $errado])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', $this->mensagem('12:52'));

        $this->assertTrue($joana->refresh()->estaBloqueado());
        $this->assertSame('login', $this->linhaDoBloqueio()->properties['origem']);
        $this->assertGuest();
    }

    public function test_acerto_no_login_zera_os_erros_da_conta(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $credenciais = ['email' => $joana->email, 'password' => 'password'];

        $this->post(route('login'), $credenciais);
        $this->errarNoDesafio(3, $joana);
        $this->post(route('login.dois-fatores'), ['codigo' => $this->codigoAtual($joana)])
            ->assertRedirect(route('dashboard'));
        $this->assertSame(0, RateLimiter::attempts(PendenciaDoisFatores::chaveDosErrosDaConta($joana)));

        $this->post(route('logout'));
        $joana->forceFill(['two_factor_ultimo_passo' => null])->save();
        $this->post(route('login'), $credenciais)->assertRedirect(route('login.dois-fatores'));
        $this->errarNoDesafio(4, $joana);

        $this->assertFalse($joana->refresh()->estaBloqueado());
    }

    public function test_quinto_erro_no_login_mostra_a_mensagem_do_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password']);
        $this->errarNoDesafio(4, $joana);
        $errado = $this->codigoAtual($joana) === '000000' ? '111111' : '000000';

        $this->post(route('login.dois-fatores'), ['codigo' => $errado])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', $this->mensagem('12:52'));
    }

    public function test_desafio_aberto_de_conta_bloqueada_mostra_a_mensagem_do_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Confirmacao);

        $this->get(route('login.dois-fatores'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', $this->mensagem('12:52'));
        $this->assertGuest();
    }

    public function test_codigo_enviado_a_um_desafio_de_conta_bloqueada_mostra_a_mensagem_do_bloqueio(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->ativarDoisFatores($joana);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));

        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password']);
        $this->servico()->bloquear($joana->refresh(), OrigemDoBloqueio::Confirmacao);

        $this->post(route('login.dois-fatores'), ['codigo' => $this->codigoAtual($joana)])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', $this->mensagem('12:52'));
        $this->assertGuest();
    }

    public function test_quinto_erro_na_confirmacao_encerra_e_bloqueia(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        [, $joana] = $this->redeComJoana();
        $this->actingAs($joana);

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])->assertSessionHasErrors('valor');
        }
        $this->assertFalse($joana->refresh()->estaBloqueado());

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', $this->mensagemSenha('12:52'));

        $this->assertGuest();
        $this->assertTrue($joana->refresh()->estaBloqueado());
        $this->assertSame('confirmacao', $this->linhaDoBloqueio()->properties['origem']);
    }

    public function test_confirmacao_exigida_por_risco_segue_a_mesma_regra(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        $this->travelTo(Carbon::parse('2026-12-20 15:42:00', 'UTC'));
        [, $joana] = $this->redeComJoana();
        $this->actingAs($joana);
        $sessao = [ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true];

        for ($i = 0; $i < 4; $i++) {
            $this->withSession($sessao)->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
                ->assertSessionHasErrors('valor');
        }

        // Com a area logada ativa, o estouro tambem suspende a usuaria comum: a tela mostra a
        // suspensao (que so o Admin desfaz), e a conta fica bloqueada do mesmo jeito.
        $this->withSession($sessao)->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', SuspensaoDeConta::MENSAGEM);

        $this->assertGuest();
        $this->assertTrue($joana->refresh()->estaBloqueado());
        $this->assertTrue($joana->estaSuspenso());
        $this->assertSame('confirmacao', $this->linhaDoBloqueio()->properties['origem']);
    }

    public function test_senha_errada_de_quem_nao_tem_2fa_tambem_bloqueia(): void
    {
        [, $joana] = $this->redeComJoana();
        $this->assertFalse($joana->temDoisFatoresAtivo());
        $this->actingAs($joana);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => 'senha-errada-123']);
        }

        $this->assertGuest();
        $this->assertTrue($joana->refresh()->estaBloqueado());
        $this->post(route('login'), ['email' => $joana->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
