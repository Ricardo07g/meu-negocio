<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Event, Log};
use Mockery;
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

        Event::assertDispatched(VerificacaoExigida::class, fn (VerificacaoExigida $e) => $e->nivel === NivelDeRisco::Alto && $e->contexto->usuarioId === 7);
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
    }
}
