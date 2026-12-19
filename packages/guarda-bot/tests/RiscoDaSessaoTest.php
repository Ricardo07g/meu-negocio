<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\{ArrayStore, Repository as CacheRepository};
use Illuminate\Contracts\Cache\{Factory, Repository};
use Illuminate\Http\Request;
use Illuminate\Session\{ArraySessionHandler, Store};
use Illuminate\Support\Facades\Event;
use Ricardo07g\GuardaBot\Eventos\AutomacaoSuspeita;
use Ricardo07g\GuardaBot\{NivelDeRisco, RiscoDaSessao};
use RuntimeException;

class RiscoDaSessaoTest extends TestCase
{
    private function risco(): RiscoDaSessao
    {
        return $this->app->make(RiscoDaSessao::class);
    }

    private function comSessao(): Request
    {
        return $this->requisicao($this->cabecalhosDeNavegador(), tokenDaSessao: self::TOKEN);
    }

    public function test_sem_motivos_o_nivel_e_baixo_e_nada_e_emitido(): void
    {
        Event::fake([AutomacaoSuspeita::class]);

        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->registrar($this->comSessao(), [], false));

        Event::assertNotDispatched(AutomacaoSuspeita::class);
    }

    public function test_soma_acima_do_limiar_de_atencao_sobe_para_medio_e_emite_uma_vez(): void
    {
        Event::fake([AutomacaoSuspeita::class]);
        $request = $this->comSessao();

        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->registrar($request, ['sem_accept_language' => 30], false));
        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['ambiente_incoerente' => 30], false));
        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['ambiente_incoerente' => 30], false));

        Event::assertDispatchedTimes(AutomacaoSuspeita::class, 1);
    }

    public function test_motivo_forte_sobe_direto_para_alto(): void
    {
        Event::fake([AutomacaoSuspeita::class]);

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($this->comSessao(), ['automacao_declarada' => 100], false));

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Alto
            && $e->motivos === ['automacao_declarada' => 100]);
    }

    public function test_sinal_de_interacao_nunca_leva_ao_alto(): void
    {
        $nivel = $this->risco()->registrar($this->comSessao(), [
            'sem_interacao' => 20,
            'eventos_sinteticos' => 20,
            'sem_accept_language' => 30,
        ], false);

        $this->assertSame(NivelDeRisco::Medio, $nivel);
    }

    public function test_ambiente_somado_a_volume_suave_e_alto(): void
    {
        $request = $this->comSessao();

        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->registrar($request, ['navegador_automatizado' => 0], false));
        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['volume_suave' => 40], false));
        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($request, ['navegador_automatizado' => 50], false));
    }

    public function test_ambiente_e_depois_volume_suave_e_alto(): void
    {
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['navegador_automatizado' => 50], false);

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($request, ['volume_suave' => 40], false));
    }

    public function test_motivo_com_peso_zero_nao_conta(): void
    {
        Event::fake([AutomacaoSuspeita::class]);

        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->registrar($this->comSessao(), ['automacao_declarada' => 0], true));

        Event::assertNotDispatched(AutomacaoSuspeita::class);
    }

    public function test_motivos_expiram_depois_da_janela(): void
    {
        $request = $this->comSessao();

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['volume_suave' => 40], false));

        $this->travel(31)->minutes();

        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->nivel($request));
    }

    public function test_motivo_repetido_mantem_o_maior_peso(): void
    {
        Event::fake([AutomacaoSuspeita::class]);
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['sem_accept_language' => 50], false);
        $this->risco()->registrar($request, ['sem_accept_language' => 10], false);

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->nivel($request));
    }

    public function test_sessoes_diferentes_nao_se_misturam(): void
    {
        $a = $this->comSessao();
        $b = $this->comSessao();

        $this->risco()->registrar($a, ['automacao_declarada' => 100], false);

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->nivel($a));
        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->nivel($b));
    }

    public function test_sem_sessao_calcula_so_com_os_motivos_da_requisicao(): void
    {
        $request = $this->requisicao($this->cabecalhosDeNavegador());

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($request, ['automacao_declarada' => 100], false));
        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->nivel($request));
        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->registrar($request, [], false));
    }

    public function test_falha_no_cache_nao_derruba_a_requisicao(): void
    {
        $loja = new class(new ArrayStore) extends CacheRepository
        {
            public function get($key, $default = null): never
            {
                throw new RuntimeException('cache fora do ar');
            }

            public function put($key, $value, $ttl = null): never
            {
                throw new RuntimeException('cache fora do ar');
            }
        };

        $fabrica = new class($loja) implements Factory
        {
            public function __construct(private readonly Repository $loja) {}

            public function store($name = null): Repository
            {
                return $this->loja;
            }
        };

        $risco = new RiscoDaSessao($fabrica, $this->app->make('events'));

        $this->assertSame(NivelDeRisco::Alto, $risco->registrar($this->comSessao(), ['automacao_declarada' => 100], false));
        $this->assertSame(NivelDeRisco::Baixo, $risco->nivel($this->comSessao()));
    }

    public function test_evento_carrega_o_contexto_sem_dado_pessoal(): void
    {
        Event::fake([AutomacaoSuspeita::class]);
        $this->app['router']->get('/painel', fn () => 'ok')->name('painel.inicio');

        $request = Request::create('/painel', 'GET');
        $request->setRouteResolver(fn () => $this->app['router']->getRoutes()->match($request));
        $request->setUserResolver(fn () => new GenericUser(['id' => 7]));
        $sessao = new Store('teste', new ArraySessionHandler(120));
        $request->setLaravelSession($sessao);

        $this->risco()->registrar($request, ['automacao_declarada' => 100], true);

        Event::assertDispatched(AutomacaoSuspeita::class, function (AutomacaoSuspeita $e) use ($sessao) {
            return $e->contexto->usuarioId === 7
                && preg_match('/^[0-9a-f]{32}$/', (string) $e->contexto->sessao) === 1
                && $e->contexto->sessao !== $sessao->getId()
                && $e->contexto->rota === 'painel.inicio'
                && $e->observacao === true;
        });
    }
}
