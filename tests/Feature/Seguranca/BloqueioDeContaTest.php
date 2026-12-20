<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, Mudanca};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, TipoAtor, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, BloqueioDeConta};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\{Exceptions, Hash, Log, Mail, Password};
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

    private function mensagem(string $horario): string
    {
        return "Por segurança, esta conta está bloqueada até as {$horario} por causa de várias tentativas com o código errado. Se não foi você, redefina sua senha.";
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
        $this->assertSame(
            'Alguém tentou entrar ou confirmar uma ação na sua conta e errou o código do aplicativo 5 vezes. A conta ficou bloqueada por 10 minutos. Se não foi você, troque a senha.',
            TipoAviso::ContaBloqueadaPorErros->texto(),
        );
        $this->assertSame('Conta bloqueada por erros no código — Meu Negócio', TipoAviso::ContaDeUsuarioBloqueada->assunto());
        $this->assertSame(
            'Uma conta da sua rede ficou bloqueada por 10 minutos por erros no código do aplicativo. Ela libera sozinha.',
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

        $this->assertSame($this->mensagem('12:53'), $this->servico()->mensagem($joana->refresh()));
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
            ->assertSessionHasErrors(['email' => $this->mensagem('12:52')]);
        $this->assertGuest();

        // Requisicao JSON (busca AJAX, janela das Configuracoes): 401 com a mensagem.
        $this->actingAs($joana->refresh())
            ->getJson(route('dashboard'))
            ->assertStatus(401)
            ->assertJson(['message' => $this->mensagem('12:52')]);
        $this->assertGuest();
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
}
