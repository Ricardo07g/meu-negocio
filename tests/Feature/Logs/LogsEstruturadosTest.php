<?php

declare(strict_types=1);

namespace Tests\Feature\Logs;

use App\Http\Middleware\{CabecalhosSeguranca, IdentificarRequisicao};
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\{Auth, Context, Log, Route};
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Logs estruturados: id da requisicao + ids do tenant no Context (so ids, nunca dado pessoal).
 */
class LogsEstruturadosTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logs = new TestHandler;
        // `extend` reamarra o closure ao LogManager: capture o handler numa variavel local.
        $handler = $this->logs;
        Log::extend('memoria', fn (): Logger => new Logger('teste', [$handler]));
        config(['logging.channels.teste' => ['driver' => 'memoria'], 'logging.default' => 'teste']);

        Route::middleware(['web', 'auth', 'verificar.empresa'])->get('/__log-teste', function () {
            Log::info('linha do teste');
            JobQueEspia::dispatchSync();

            return 'ok';
        });
    }

    public function test_resposta_traz_um_uuid_v4_no_cabecalho(): void
    {
        $resposta = $this->get('/login');

        $this->assertMatchesRegularExpression(self::UUID, (string) $resposta->headers->get('X-Request-Id'));
    }

    public function test_valor_enviado_pelo_cliente_e_ignorado(): void
    {
        $resposta = $this->withHeader('X-Request-Id', 'forjado-123')->get('/login');

        $this->assertNotSame('forjado-123', $resposta->headers->get('X-Request-Id'));
        $this->assertMatchesRegularExpression(self::UUID, (string) $resposta->headers->get('X-Request-Id'));
    }

    public function test_dois_requests_geram_ids_diferentes(): void
    {
        $a = $this->get('/login')->headers->get('X-Request-Id');
        $b = $this->get('/login')->headers->get('X-Request-Id');

        $this->assertNotSame($a, $b);
    }

    public function test_cabecalho_tambem_sai_em_redirect_e_em_404(): void
    {
        $this->get('/dashboard')->assertRedirect()->assertHeader('X-Request-Id');
        $this->get('/rota-que-nao-existe')->assertNotFound()->assertHeader('X-Request-Id');
    }

    public function test_middleware_e_global_e_roda_antes_do_cabecalho_de_seguranca(): void
    {
        $globais = $this->app->make(Kernel::class)->getGlobalMiddleware();

        $this->assertContains(IdentificarRequisicao::class, $globais);
        $this->assertLessThan(
            array_search(CabecalhosSeguranca::class, $globais, true),
            array_search(IdentificarRequisicao::class, $globais, true),
        );
    }

    public function test_linha_de_log_do_request_leva_os_ids_e_nenhum_dado_pessoal(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRedeAutenticada();

        $resposta = $this->get('/__log-teste')->assertOk();

        $registro = collect($this->logs->getRecords())->first(fn ($r) => $r->message === 'linha do teste');
        $this->assertNotNull($registro);

        $extra = $registro->extra;
        $this->assertSame($resposta->headers->get('X-Request-Id'), $extra['request_id']);
        $this->assertSame($usuario->id, $extra['usuario_id']);
        $this->assertSame($rede->id, $extra['rede_id']);

        $this->assertNotSame('', (string) $usuario->nome);
        $json = (new JsonFormatter)->format($registro);
        $this->assertStringNotContainsString((string) $usuario->email, $json);
        $this->assertStringNotContainsString((string) $usuario->nome, $json);
    }

    public function test_empresa_de_contexto_entra_no_contexto_quando_ha_uma_so(): void
    {
        ['empresa' => $empresa] = $this->criarRedeAutenticada();

        $this->get('/__log-teste')->assertOk();

        $registro = collect($this->logs->getRecords())->first(fn ($r) => $r->message === 'linha do teste');
        $this->assertSame($empresa->id, $registro->extra['empresa_id']);
    }

    public function test_job_despachado_durante_o_request_ve_o_request_id(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->get('/__log-teste')->assertOk();

        $this->assertSame($resposta->headers->get('X-Request-Id'), JobQueEspia::$requestId);
    }

    /** @return string[] */
    private function canaisDe(string $canal, array $env): array
    {
        $repo = Env::getRepository();
        foreach ($env as $k => $v) {
            $v === null ? $repo->clear($k) : $repo->set($k, $v);
        }

        try {
            return (require config_path('logging.php'))['channels'][$canal]['channels'];
        } finally {
            foreach (array_keys($env) as $k) {
                $repo->clear($k);
            }
        }
    }

    public function test_canal_seguranca_com_variavel_vazia_segue_o_log_stack(): void
    {
        $this->assertSame(['stderr'], $this->canaisDe('seguranca', ['LOG_SEGURANCA_CANAIS' => '', 'LOG_STACK' => 'stderr']));
    }

    public function test_canal_seguranca_usa_a_propria_variavel_quando_preenchida(): void
    {
        $this->assertSame(['single', 'stderr'], $this->canaisDe('seguranca', ['LOG_SEGURANCA_CANAIS' => 'single,stderr', 'LOG_STACK' => 'daily']));
    }

    public function test_nomes_de_canais_sao_aparados_no_stack_e_no_seguranca(): void
    {
        $this->assertSame(['stderr', 'single'], $this->canaisDe('seguranca', ['LOG_SEGURANCA_CANAIS' => ' stderr , single ']));
        $this->assertSame(['stderr', 'single'], $this->canaisDe('stack', ['LOG_STACK' => 'stderr, single']));
    }

    public function test_contexto_nao_guarda_email_nem_nome(): void
    {
        ['usuario' => $usuario] = $this->criarRedeAutenticada();

        $this->get('/__log-teste')->assertOk();

        $this->assertArrayNotHasKey('email', Context::all());
        $this->assertArrayNotHasKey('nome', Context::all());
        $json = json_encode(Context::all());
        $this->assertStringNotContainsString((string) $usuario->email, $json);
        $this->assertStringNotContainsString((string) $usuario->nome, $json);
    }

    public function test_logout_limpa_os_ids_do_tenant_do_contexto(): void
    {
        $this->criarRedeAutenticada();
        $this->get('/__log-teste')->assertOk();
        $this->assertNotNull(Context::get('usuario_id'));

        Auth::guard('web')->logout();

        foreach (['usuario_id', 'rede_id', 'empresa_id'] as $chave) {
            $this->assertFalse(Context::has($chave), $chave);
        }
    }

    public function test_stderr_usa_json_e_existe_canal_seguranca(): void
    {
        $this->assertSame(JsonFormatter::class, config('logging.channels.stderr.formatter'));
        $this->assertIsArray(config('logging.channels.seguranca'));
        $this->assertSame('stack', config('logging.channels.seguranca.driver'));
    }
}

class JobQueEspia
{
    use Dispatchable;

    public static ?string $requestId = null;

    public function handle(): void
    {
        self::$requestId = Context::get('request_id');
    }
}
