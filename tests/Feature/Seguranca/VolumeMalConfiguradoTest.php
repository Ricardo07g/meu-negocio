<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Support\LimitesDeVolume;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Log, Route};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Limite de volume malformado no ambiente (GuardaBot parte 2, fase B): o middleware do pacote
 * recusa parametro invalido com excecao — em toda requisicao do balde, ate em `observar`. O app
 * confere o "suave,duro,janela" ao montar a rota e, se nao servir, avisa no log e usa o padrao.
 *
 * Variavel pelo AMBIENTE, antes de a aplicacao subir: routes/web.php le os limites ao registrar
 * as rotas (mesmo motivo do VolumeNasRotasTest).
 */
class VolumeMalConfiguradoTest extends TestCase
{
    use RefreshDatabase;

    private const VARIAVEL = 'SEGURANCA_VOLUME_CLIENTES';

    protected function setUp(): void
    {
        $_SERVER[self::VARIAVEL] = $_ENV[self::VARIAVEL] = 'cento e cinquenta';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIAVEL], $_ENV[self::VARIAVEL]);

        parent::tearDown();
    }

    public function test_rota_usa_o_padrao_e_segue_funcionando(): void
    {
        $this->assertSame('cento e cinquenta', config('seguranca.volume.clientes'));

        foreach (['observar', 'ativo'] as $modo) {
            config(['guarda-bot.volume.modo' => $modo]);
            $this->actingAs($this->criarRede($modo)['usuario']);

            $this->get(route('clientes.index'))->assertOk();
        }

        $this->assertContains(
            'guarda-bot.volume:clientes,150,500,600',
            array_map('strval', Route::getRoutes()->getByName('clientes.index')->gatherMiddleware()),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function valoresInvalidos(): array
    {
        return [
            'texto' => ['cento e cinquenta'],
            'faltando a janela' => ['150,500'],
            'sobrando um' => ['150,500,600,1'],
            'zero' => ['0,500,600'],
            'negativo' => ['150,500,-1'],
            'decimal' => ['150,500.5,600'],
            'duro abaixo do suave' => ['500,150,600'],
            'vazio' => [''],
        ];
    }

    #[DataProvider('valoresInvalidos')]
    public function test_valor_invalido_avisa_no_log_e_cai_no_padrao(string $valor): void
    {
        config(['seguranca.volume.usuarios' => $valor]);
        Log::shouldReceive('channel')->with('seguranca')->andReturnSelf();
        Log::shouldReceive('warning')->once()->withArgs(fn (string $mensagem, array $contexto) => $contexto['evento'] === 'seguranca.volume_mal_configurado'
            && $contexto['balde'] === 'usuarios'
            && $contexto['padrao'] === '60,200,600');

        $this->assertSame('guarda-bot.volume:usuarios,60,200,600', LimitesDeVolume::middleware('usuarios'));
    }

    public function test_valor_valido_passa_sem_aviso_e_sem_espacos(): void
    {
        config(['seguranca.volume.usuarios' => ' 5, 10 ,60 ']);
        Log::shouldReceive('warning')->never();

        $this->assertSame('guarda-bot.volume:usuarios,5,10,60', LimitesDeVolume::middleware('usuarios'));
    }
}
