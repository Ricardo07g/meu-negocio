<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Event, Log};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada, VerificacaoExigida};
use Symfony\Component\HttpFoundation\Response;

class AvaliarSessaoTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('guarda-bot.area_logada.modo', 'ativo');
        $app['config']->set('guarda-bot.sinais_navegador.modo', 'ativo');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new GenericUser(['id' => 7]));
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['web', 'guarda-bot.sessao'])->get('/painel', fn () => 'ok');
        $router->middleware(['web', 'guarda-bot.sessao'])->post('/painel', fn (Request $request) => response()->json($request->all()));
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

    private function exigirComCodigo409(): void
    {
        $this->app->bind(RespostaADecisao::class, fn () => new class implements RespostaADecisao
        {
            public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
            {
                return $decisao === Decisao::ExigirVerificacao ? response('verifique', 409) : null;
            }
        });
    }

    public function test_navegador_humano_passa_sem_evento(): void
    {
        Event::fake();

        $this->withHeaders($this->cabecalhosDeNavegador())->get('/painel')->assertOk();
        $this->withHeaders($this->cabecalhosDeNavegador())
            ->post('/painel', $this->sinais(token: $this->app['session.store']->token()))
            ->assertOk();

        Event::assertNotDispatched(AutomacaoSuspeita::class);
        Event::assertNotDispatched(VerificacaoExigida::class);
    }

    public function test_robo_declarado_na_area_logada_sobe_para_alto_e_exige_verificacao(): void
    {
        Event::fake();

        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertOk();

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Alto && $e->observacao === false);
        Event::assertNotDispatched(VerificacaoExigida::class);

        $this->exigirComCodigo409();

        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertStatus(409);

        Event::assertDispatched(VerificacaoExigida::class, fn (VerificacaoExigida $e) => $e->nivel === NivelDeRisco::Alto
            && $e->contexto->usuarioId === 7
            && $e->origem === 'sessao'
            && ($e->motivos['automacao_declarada'] ?? null) === 100);
        Event::assertNotDispatched(RequisicaoRecusada::class);
    }

    public function test_modo_observar_emite_marcado_e_nunca_exige(): void
    {
        config(['guarda-bot.area_logada.modo' => 'observar']);
        $this->exigirComCodigo409();
        Event::fake();

        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertOk();

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->observacao === true && $e->nivel === NivelDeRisco::Alto);
        Event::assertNotDispatched(VerificacaoExigida::class);
    }

    public function test_desligado_nao_avalia(): void
    {
        config(['guarda-bot.area_logada.modo' => 'desligado']);
        $this->exigirComCodigo409();
        Event::fake();
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();

        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertOk();

        Event::assertNotDispatched(AutomacaoSuspeita::class);
        Event::assertNotDispatched(VerificacaoExigida::class);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_usa_os_detectores_da_area_logada_e_nao_a_armadilha(): void
    {
        $contextos = [];
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();
        $log->shouldReceive('warning')->andReturnUsing(function (string $mensagem, array $contexto) use (&$contextos): void {
            $contextos[] = $contexto;
        });

        $this->withHeaders($this->cabecalhosDeNavegador())->post('/painel', ['nome' => 'x'])->assertOk();

        $this->assertNotEmpty($contextos);
        foreach ($contextos as $contexto) {
            $this->assertArrayNotHasKey('armadilha_ausente', $contexto['motivos']);
        }
    }

    public function test_registra_no_log_o_veredito_com_sinal(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();

        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertOk();

        $log->shouldHaveReceived('warning')->once()->with('guarda-bot: requisicao suspeita', Mockery::on(
            fn (array $contexto): bool => $contexto['modo'] === 'ativo' && $contexto['acao'] === 'avaliada',
        ));
    }

    public function test_requisicao_limpa_nao_toca_o_log(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();

        $this->withHeaders($this->cabecalhosDeNavegador())->get('/painel')->assertOk();

        $log->shouldNotHaveReceived('warning');
        $this->assertSame([], $this->chavesDeRisco());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modos(): array
    {
        return ['ativo' => ['ativo'], 'observar' => ['observar'], 'desligado' => ['desligado']];
    }

    #[DataProvider('modos')]
    public function test_o_campo_dos_sinais_nao_chega_a_aplicacao(string $modo): void
    {
        config(['guarda-bot.area_logada.modo' => $modo]);

        $this->withSession(['_token' => self::TOKEN])->withHeaders($this->cabecalhosDeNavegador())
            ->post('/painel', ['nome' => 'x'] + $this->sinais())
            ->assertOk()
            ->assertExactJson(['nome' => 'x']);
    }

    public function test_sem_interacao_com_prova_valida_fica_baixo_e_nao_exige(): void
    {
        $this->exigirComCodigo409();
        Event::fake();

        $this->withSession(['_token' => self::TOKEN])->withHeaders($this->cabecalhosDeNavegador())
            ->post('/painel', $this->sinais(['i' => ['c' => 0, 's' => 0]]))
            ->assertOk();

        Event::assertNotDispatched(VerificacaoExigida::class);
    }

    public function test_sem_prova_js_com_sinais_ativo_sobe_para_medio_e_exige(): void
    {
        $this->exigirComCodigo409();
        Event::fake();

        $this->withHeaders($this->cabecalhosDeNavegador())->post('/painel', ['nome' => 'x'])->assertStatus(409);

        Event::assertDispatched(VerificacaoExigida::class, fn (VerificacaoExigida $e) => $e->nivel === NivelDeRisco::Medio);
    }

    public function test_sessao_ja_em_alto_exige_verificacao_mesmo_com_motivo_de_peso_zero(): void
    {
        $this->exigirComCodigo409();
        // Mesma sessao nas duas requisicoes: o cliente de teste nao reaproveita o cookie.
        $this->withCookie((string) config('session.cookie'), str_repeat('a', 40));
        $this->withHeaders(['User-Agent' => 'curl/8.5.0'])->get('/painel')->assertStatus(409);

        config(['guarda-bot.sinais_navegador.modo' => 'observar']);
        Event::fake();

        // Chrome real, sem payload: so sem_prova_js, que em observar pesa 0.
        $this->withCookie((string) config('session.cookie'), str_repeat('a', 40))
            ->withHeaders($this->cabecalhosDeNavegador())->post('/painel', ['nome' => 'x'])->assertStatus(409);

        Event::assertDispatched(VerificacaoExigida::class, fn (VerificacaoExigida $e) => $e->nivel === NivelDeRisco::Alto);
    }
}
