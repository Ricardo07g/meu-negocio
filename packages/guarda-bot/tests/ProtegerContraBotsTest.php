<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Event, Log};
use Mockery;
use Mockery\MockInterface;
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada};
use Ricardo07g\GuardaBot\Http\Middleware\ProtegerContraBots;
use Ricardo07g\GuardaBot\NivelDeRisco;

class ProtegerContraBotsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('/formulario', fn (Request $request) => response()->json($request->all()))
            ->middleware(['web', 'guarda-bot'])
            ->name('formulario');

        // Sem nome: o log usa o molde da URI, nunca o valor do parametro.
        $router->post('/convite/{token}', fn () => 'ok')->middleware(['web', 'guarda-bot']);
    }

    private function curl(): array
    {
        return ['User-Agent' => 'curl/8.5.0'];
    }

    private function espiarLog(): MockInterface
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();

        return $log;
    }

    public function test_modo_desligado_nao_avalia_nem_registra(): void
    {
        config(['guarda-bot.modo' => 'desligado']);
        $log = $this->espiarLog();

        $this->withHeaders($this->curl())->post('/formulario', ['email' => 'a@b.c'])->assertOk();

        $log->shouldNotHaveReceived('warning');
    }

    public function test_modo_observar_registra_o_suspeito_e_deixa_passar(): void
    {
        $log = $this->espiarLog();

        $this->withHeaders($this->curl())->post('/formulario', ['email' => 'a@b.c'])->assertOk();

        $log->shouldHaveReceived('warning')->once()->with('guarda-bot: requisicao suspeita', Mockery::on(
            fn (array $contexto): bool => $contexto['acao'] === 'permitida'
                && $contexto['modo'] === 'observar'
                && $contexto['score'] === 100
                && array_key_exists('automacao_declarada', $contexto['motivos'])
                && $contexto['rota'] === 'formulario',
        ));
    }

    public function test_observar_loga_o_score_que_os_sinais_dariam_em_ativo(): void
    {
        $log = $this->espiarLog();
        $cabecalhos = $this->cabecalhosDeNavegador();
        unset($cabecalhos['Sec-Fetch-Site'], $cabecalhos['Sec-Fetch-Mode']);

        // HTTPS sem Sec-Fetch (30) e sem a carga do script (40, peso 0 em observar).
        $this->withSession(['_token' => self::TOKEN])
            ->withHeaders($cabecalhos)
            ->post('https://localhost/formulario', ['email' => 'a@b.c'] + $this->armadilha())
            ->assertOk();

        $log->shouldHaveReceived('warning')->once()->with('guarda-bot: requisicao suspeita', Mockery::on(
            fn (array $contexto): bool => $contexto['score'] === 30
                && $contexto['score_se_ativo'] === 70
                && $contexto['motivos'] === ['sem_sec_fetch' => 30, 'sem_prova_js' => 0],
        ));
    }

    public function test_modo_ativo_bloqueia_o_robo_sem_devolver_a_senha(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $this->espiarLog();

        $this->from('/entrar')
            ->withHeaders($this->curl())
            ->post('/formulario', ['email' => 'a@b.c', 'password' => 'segredo'])
            ->assertRedirect('/entrar')
            ->assertSessionHasErrors(ProtegerContraBots::CHAVE_ERRO)
            ->assertSessionHasInput('email', 'a@b.c')
            ->assertSessionMissing('_old_input.password');
    }

    public function test_bloqueio_nao_devolve_os_campos_do_pacote_ao_formulario(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $this->espiarLog();

        $this->from('/entrar')
            ->withHeaders($this->curl())
            ->post('/formulario', ['email' => 'a@b.c'] + $this->armadilha() + $this->sinais())
            ->assertRedirect('/entrar')
            ->assertSessionHasInput('email', 'a@b.c')
            ->assertSessionMissing('_old_input.'.config('guarda-bot.armadilha.campo'))
            ->assertSessionMissing('_old_input.'.config('guarda-bot.armadilha.campo_tempo'))
            ->assertSessionMissing('_old_input.'.config('guarda-bot.sinais_navegador.campo'));
    }

    public function test_log_de_rota_sem_nome_usa_o_molde_da_uri(): void
    {
        $log = $this->espiarLog();

        $this->withHeaders($this->curl())->post('/convite/token-secreto')->assertOk();

        $log->shouldHaveReceived('warning')->once()->with('guarda-bot: requisicao suspeita', Mockery::on(
            fn (array $contexto): bool => $contexto['rota'] === 'convite/{token}',
        ));
    }

    public function test_modo_ativo_registra_o_bloqueio(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $log = $this->espiarLog();

        $this->from('/entrar')->withHeaders($this->curl())->post('/formulario');

        $log->shouldHaveReceived('warning')->once()->with('guarda-bot: requisicao suspeita', Mockery::on(
            fn (array $contexto): bool => $contexto['acao'] === 'bloqueada',
        ));
    }

    public function test_modo_ativo_responde_403_para_quem_espera_json(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $this->espiarLog();

        $this->withHeaders($this->curl())->postJson('/formulario')->assertForbidden();
    }

    public function test_modo_ativo_deixa_passar_navegador_real_e_tira_os_campos_da_armadilha(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $log = $this->espiarLog();

        $this->withSession(['_token' => self::TOKEN])
            ->withHeaders($this->cabecalhosDeNavegador())
            ->post('/formulario', ['email' => 'a@b.c'] + $this->armadilha() + $this->sinais())
            ->assertOk()
            ->assertExactJson(['email' => 'a@b.c']);

        $log->shouldNotHaveReceived('warning');
    }

    public function test_modo_ativo_nao_bloqueia_sinal_isolado_abaixo_do_limiar(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $this->espiarLog();

        $this->withSession(['_token' => self::TOKEN])
            ->withHeaders($this->cabecalhosDeNavegador())
            ->post('/formulario', $this->armadilha(segundosAtras: 0))
            ->assertOk();
    }

    public function test_modo_desconhecido_cai_em_observar_e_nao_bloqueia(): void
    {
        config(['guarda-bot.modo' => 'ativado']);
        $this->espiarLog();

        $this->withHeaders($this->curl())->post('/formulario')->assertOk();
    }

    public function test_log_usa_o_canal_configurado(): void
    {
        config(['guarda-bot.log_canal' => 'seguranca']);
        $log = Log::spy();
        $log->shouldReceive('channel')->with('seguranca')->once()->andReturnSelf();

        $this->withHeaders($this->curl())->post('/formulario')->assertOk();

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_bloqueio_no_modo_ativo_emite_requisicao_recusada(): void
    {
        config(['guarda-bot.modo' => 'ativo']);
        $this->espiarLog();
        Event::fake();

        $this->from('/entrar')->withHeaders($this->curl())->post('/formulario');

        Event::assertDispatchedTimes(RequisicaoRecusada::class, 1);
        Event::assertDispatched(RequisicaoRecusada::class, fn (RequisicaoRecusada $e) => array_key_exists('automacao_declarada', $e->motivos)
            && $e->contexto->rota === 'formulario');
    }

    public function test_sinal_no_post_publico_emite_evento_sem_gravar_no_cache(): void
    {
        $this->espiarLog();
        Event::fake();

        // Robo sem cookie: cada POST nasce numa sessao nova, que o `regenerate()` do
        // login tornaria orfa. Gravar a janela so encheria o cache.
        $this->withHeaders($this->curl())->post('/formulario', ['email' => 'a@b.c'])->assertOk();

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Alto && $e->observacao === true);
        Event::assertNotDispatched(RequisicaoRecusada::class);
        $this->assertSame([], $this->chavesDeRisco(), 'o POST publico nao deveria gravar o risco da sessao');
    }

    /**
     * Chaves de risco gravadas na loja de cache dos testes.
     *
     * @return list<string>
     */
    private function chavesDeRisco(): array
    {
        $loja = Cache::store(config('guarda-bot.cache_store'))->getStore();
        $guardado = (fn () => $this->storage)->call($loja);

        return array_values(array_filter(
            array_map('strval', array_keys($guardado)),
            fn (string $chave) => str_contains($chave, 'guarda-bot:risco:'),
        ));
    }
}
