<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Event, Log, Route};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada, VerificacaoExigida, VolumeExcedido};
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class LimitarVolumeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('guarda-bot.volume.modo', 'ativo');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Sem login cada requisicao do teste nasce com uma sessao nova; o usuario
        // fixa a identidade que o middleware conta.
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['web', 'guarda-bot.volume:clientes,3,5,60'])->get('/clientes', fn () => 'ok');
        $router->middleware(['web', 'guarda-bot.volume:produtos,3,5,60'])->get('/produtos', fn () => 'ok');
    }

    private function acessar(int $vezes, string $uri = '/clientes', bool $json = false): array
    {
        $status = [];
        for ($i = 0; $i < $vezes; $i++) {
            $status[] = ($json ? $this->getJson($uri) : $this->get($uri))->getStatusCode();
        }

        return $status;
    }

    public function test_abaixo_do_limite_suave_passa_sem_evento(): void
    {
        Event::fake();

        $this->assertSame([200, 200, 200], $this->acessar(3));

        Event::assertNotDispatched(VolumeExcedido::class);
    }

    public function test_passar_do_limite_suave_emite_evento_medio_uma_vez(): void
    {
        Event::fake();

        $this->assertSame([200, 200, 200, 200, 200], $this->acessar(5));

        Event::assertDispatchedTimes(VolumeExcedido::class, 1);
        Event::assertDispatched(VolumeExcedido::class, fn (VolumeExcedido $e) => $e->nivel === NivelDeRisco::Medio
            && $e->contagem === 4 && $e->limite === 3 && $e->janela === 60 && $e->balde === 'clientes' && $e->observacao === false);
    }

    public function test_passar_do_limite_duro_emite_alto_e_recusa_no_modo_ativo(): void
    {
        Event::fake();

        $status = $this->acessar(6);

        $this->assertSame(429, $status[5]);
        Event::assertDispatched(VolumeExcedido::class, fn (VolumeExcedido $e) => $e->nivel === NivelDeRisco::Alto && $e->contagem === 6 && $e->limite === 5);
        Event::assertDispatchedTimes(VolumeExcedido::class, 2);
        Event::assertDispatchedTimes(RequisicaoRecusada::class, 1);
        Event::assertDispatched(RequisicaoRecusada::class, fn (RequisicaoRecusada $e) => $e->motivos === ['volume_duro' => 100]);
    }

    public function test_modo_observar_conta_emite_marcado_e_nunca_recusa(): void
    {
        config(['guarda-bot.volume.modo' => 'observar']);
        Event::fake();

        $this->assertSame(array_fill(0, 10, 200), $this->acessar(10));

        Event::assertDispatched(VolumeExcedido::class, fn (VolumeExcedido $e) => $e->observacao === true);
        Event::assertNotDispatched(VolumeExcedido::class, fn (VolumeExcedido $e) => $e->observacao === false);
        Event::assertNotDispatched(RequisicaoRecusada::class);
        Event::assertNotDispatched(AutomacaoSuspeita::class);
    }

    public function test_modo_desligado_nao_conta(): void
    {
        config(['guarda-bot.volume.modo' => 'desligado']);
        Event::fake();

        $this->assertSame(array_fill(0, 8, 200), $this->acessar(8));

        Event::assertNotDispatched(VolumeExcedido::class);
    }

    public function test_conta_por_usuario_e_nao_mistura_baldes(): void
    {
        Event::fake();

        $this->acessar(4);
        $this->acessar(3, '/produtos');
        Event::assertDispatchedTimes(VolumeExcedido::class, 1);

        // Outro usuario recomeca do zero, no mesmo balde.
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->acessar(3);
        Event::assertDispatchedTimes(VolumeExcedido::class, 1);
    }

    public function test_recusa_responde_json_para_quem_espera_json(): void
    {
        $this->acessar(5, json: true);

        $this->getJson('/clientes')->assertStatus(429)->assertJson(['message' => config('guarda-bot.mensagem')]);
    }

    public function test_exigir_verificacao_usa_a_resposta_registrada_pelo_app(): void
    {
        $this->app->instance(RespostaADecisao::class, new class implements RespostaADecisao
        {
            public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
            {
                return $decisao === Decisao::ExigirVerificacao ? response('verifique', 409) : null;
            }
        });
        Event::fake([VerificacaoExigida::class, VolumeExcedido::class]);

        $status = $this->acessar(4);

        $this->assertSame(409, $status[3]);
        Event::assertDispatchedTimes(VerificacaoExigida::class, 1);
        Event::assertDispatched(VerificacaoExigida::class, fn (VerificacaoExigida $e) => $e->origem === 'volume'
            && $e->motivos === ['volume_suave' => 40]
            && $e->nivel === NivelDeRisco::Medio);
    }

    public function test_exigir_verificacao_com_o_binding_padrao_segue_sem_evento(): void
    {
        Event::fake([VerificacaoExigida::class, VolumeExcedido::class]);

        $this->assertSame(200, $this->acessar(4)[3]);

        Event::assertNotDispatched(VerificacaoExigida::class);
    }

    public function test_falha_no_cache_deixa_passar(): void
    {
        $this->app->instance(Factory::class, new class implements Factory
        {
            public function store($name = null)
            {
                throw new RuntimeException('cache fora');
            }
        });
        Log::spy();

        $this->assertSame([200, 200], $this->acessar(2));

        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_volume_duro_sobe_o_risco_da_sessao_para_alto(): void
    {
        Event::fake([AutomacaoSuspeita::class, VolumeExcedido::class, RequisicaoRecusada::class]);

        $this->acessar(6);

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Alto);
    }

    public function test_peso_do_volume_duro_vem_da_config(): void
    {
        config(['guarda-bot.pesos.volume_duro' => 77]);
        Event::fake([VolumeExcedido::class, AutomacaoSuspeita::class, RequisicaoRecusada::class]);

        $this->acessar(6);

        Event::assertDispatched(RequisicaoRecusada::class, fn (RequisicaoRecusada $e) => $e->motivos === ['volume_duro' => 77]);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function parametrosInvalidos(): array
    {
        return [
            'suave zero' => ['clientes,0,5'],
            'duro menor que suave' => ['clientes,10,5'],
            'duro nao numerico' => ['clientes,3,abc'],
            'janela zero' => ['clientes,3,5,0'],
            'balde vazio' => [',3,5'],
            'sem parametros' => [null],
            'dois pontos sem nada' => [''],
            'so o balde' => ['clientes'],
            'sem o limite duro' => ['clientes,3'],
        ];
    }

    #[DataProvider('parametrosInvalidos')]
    public function test_parametros_invalidos_lancam_excecao(?string $parametros): void
    {
        $this->withoutExceptionHandling();
        $middleware = $parametros === null ? 'guarda-bot.volume' : 'guarda-bot.volume:'.$parametros;
        Route::middleware(['web', $middleware])->get('/invalida', fn () => 'ok');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('guarda-bot.volume');

        $this->get('/invalida');
    }

    public function test_anonimo_sem_cookie_conta_por_ip(): void
    {
        // Sem login: tira o usuario fixado no setUp.
        $this->app['auth']->guard()->forgetUser();
        Route::middleware(['web', 'guarda-bot.volume:anonimo,1,2,60'])->get('/anonimo', fn () => 'ok');

        $this->assertSame([200, 200, 429], $this->acessar(3, '/anonimo'));
    }

    public function test_anonimo_conta_pelo_ip_mesmo_trocando_o_cookie_de_sessao(): void
    {
        $this->app['auth']->guard()->forgetUser();
        Route::middleware(['web', 'guarda-bot.volume:anonimo,1,2,60'])->get('/anonimo', fn () => 'ok');
        $cookie = (string) config('session.cookie');

        $status = [];
        for ($i = 0; $i < 3; $i++) {
            $status[] = $this->withCookie($cookie, bin2hex(random_bytes(20)))->get('/anonimo')->getStatusCode();
        }

        $this->assertSame([200, 200, 429], $status);
    }
}
