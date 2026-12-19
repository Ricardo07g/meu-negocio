<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\{ArrayStore, Repository as CacheRepository};
use Illuminate\Contracts\Cache\{Factory, Repository};
use Illuminate\Http\Request;
use Illuminate\Session\{ArraySessionHandler, Store};
use Illuminate\Support\Facades\{Cache, Event, Log};
use Ricardo07g\GuardaBot\{Contexto, NivelDeRisco, RiscoDaSessao};
use Ricardo07g\GuardaBot\Eventos\AutomacaoSuspeita;
use RuntimeException;

class RiscoDaSessaoTest extends TestCase
{
    private function risco(): RiscoDaSessao
    {
        return $this->app->make(RiscoDaSessao::class);
    }

    /**
     * Chaves de risco gravadas na loja padrao (ArrayStore dos testes).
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
        Event::fake([AutomacaoSuspeita::class]);
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['automacao_declarada' => 100], false);
        $this->travel(20)->minutes();
        $this->risco()->registrar($request, ['sem_accept_language' => 10], false);
        $this->travel(11)->minutes();

        // t0+31: A (forte) venceu pelo carimbo, B (20 min) ainda esta na janela.
        // O TTL foi renovado pela gravacao de B, entao so o filtro de tempo derruba A.
        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->nivel($request));

        $this->travel(20)->minutes();
        $this->assertSame(NivelDeRisco::Baixo, $this->risco()->nivel($request));
    }

    public function test_registrar_sem_motivo_com_peso_nao_grava_no_cache(): void
    {
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;

        $this->risco()->registrar($request, [], false);
        $this->risco()->registrar($request, ['x' => 0], true);

        $this->assertNull(Cache::store(config('guarda-bot.cache_store'))->get($chave));
    }

    public function test_registrar_sem_peso_devolve_o_nivel_real_da_sessao(): void
    {
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;
        $loja = Cache::store(config('guarda-bot.cache_store'));

        // Antes do primeiro uso: o RiscoDaSessao e singleton e guarda o dispatcher.
        Event::fake([AutomacaoSuspeita::class]);

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($request, ['automacao_declarada' => 100], false));
        $janela = $loja->get($chave);

        $this->travel(5)->minutes();

        $this->assertSame(NivelDeRisco::Alto, $this->risco()->registrar($request, ['sem_prova_js' => 0], false));

        // So o evento da primeira chamada: o motivo de peso 0 nao emite de novo.
        Event::assertDispatchedTimes(AutomacaoSuspeita::class, 1);
        $this->assertSame($janela, $loja->get($chave));
    }

    public function test_falta_de_prova_js_com_volume_suave_fica_em_medio(): void
    {
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['sem_prova_js' => 40], false);

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['volume_suave' => 40], false));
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
        $this->assertSame([], $this->chavesDeRisco());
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

        Log::spy();

        $risco = new RiscoDaSessao($fabrica, $this->app->make('events'));

        $this->assertSame(NivelDeRisco::Alto, $risco->registrar($this->comSessao(), ['automacao_declarada' => 100], false));
        $this->assertSame(NivelDeRisco::Baixo, $risco->nivel($this->comSessao()));

        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_ambiente_incoerente_com_volume_suave_fica_medio(): void
    {
        // Webview de app e navegador derivado produzem `ambiente_incoerente`: heuristica
        // fraca nao leva ao alto, nem somada ao volume.
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['ambiente_incoerente' => 30], false);

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['volume_suave' => 40], false));
    }

    public function test_sem_interacao_com_volume_suave_fica_medio(): void
    {
        $request = $this->comSessao();

        $this->risco()->registrar($request, ['sem_interacao' => 20], false);

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['volume_suave' => 40], false));
    }

    public function test_sem_persistir_calcula_so_com_a_chamada_e_nao_grava(): void
    {
        // Antes do primeiro uso: o RiscoDaSessao e singleton e guarda o dispatcher.
        Event::fake([AutomacaoSuspeita::class]);
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;
        $loja = Cache::store(config('guarda-bot.cache_store'));

        $this->risco()->registrar($request, ['volume_suave' => 40], false);
        $janela = $loja->get($chave);

        // Lendo a janela (volume_suave), seria alto. Sem persistir, so a chamada conta.
        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['navegador_automatizado' => 50], true, persistir: false));
        $this->assertSame($janela, $loja->get($chave));

        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Medio
            && $e->motivos === ['navegador_automatizado' => 50]
            && $e->observacao === true);
    }

    public function test_sem_persistir_e_sem_sessao_previa_nao_deixa_chave_e_emite(): void
    {
        Event::fake([AutomacaoSuspeita::class]);

        $nivel = $this->risco()->registrar($this->comSessao(), ['automacao_declarada' => 100, 'sem_prova_js' => 0], false, persistir: false);

        $this->assertSame(NivelDeRisco::Alto, $nivel);
        $this->assertSame([], $this->chavesDeRisco());
        Event::assertDispatched(AutomacaoSuspeita::class, fn (AutomacaoSuspeita $e) => $e->nivel === NivelDeRisco::Alto
            && $e->motivos === ['automacao_declarada' => 100]);
    }

    public function test_sem_persistir_nao_toca_o_cache(): void
    {
        $fabrica = new class implements Factory
        {
            public function store($name = null): Repository
            {
                throw new RuntimeException('o cache nao deveria ser usado');
            }
        };

        Log::spy();
        Event::fake([AutomacaoSuspeita::class]);

        $risco = new RiscoDaSessao($fabrica, $this->app->make('events'));

        $this->assertSame(NivelDeRisco::Alto, $risco->registrar($this->comSessao(), ['automacao_declarada' => 100], false, persistir: false));
        $this->assertSame(NivelDeRisco::Baixo, $risco->registrar($this->comSessao(), [], false, persistir: false));

        Log::shouldNotHaveReceived('warning');
    }

    public function test_mesma_chamada_repetida_logo_em_seguida_nao_grava(): void
    {
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;
        $loja = Cache::store(config('guarda-bot.cache_store'));

        $this->risco()->registrar($request, ['sem_prova_js' => 40], false);
        $janela = $loja->get($chave);

        $this->travel(2)->minutes();

        $this->assertSame(NivelDeRisco::Medio, $this->risco()->registrar($request, ['sem_prova_js' => 40], false));
        $this->assertSame($janela, $loja->get($chave), 'motivo igual e recente nao regrava a janela');
    }

    public function test_motivo_que_volta_com_peso_maior_grava(): void
    {
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;
        $loja = Cache::store(config('guarda-bot.cache_store'));

        $this->risco()->registrar($request, ['sem_accept_language' => 10], false);
        $this->travel(1)->minutes();
        $this->risco()->registrar($request, ['sem_accept_language' => 30], false);

        $this->assertSame(30, $loja->get($chave)['sem_accept_language']['peso']);
    }

    public function test_depois_de_um_quarto_da_janela_grava_de_novo_e_renova_o_horario(): void
    {
        config(['guarda-bot.risco.janela_minutos' => 30]);
        $request = $this->comSessao();
        $chave = 'guarda-bot:risco:'.Contexto::de($request)->sessao;
        $loja = Cache::store(config('guarda-bot.cache_store'));

        $this->risco()->registrar($request, ['sem_prova_js' => 40], false);
        $this->travel(8)->minutes();
        $agora = now()->getTimestamp();

        $this->risco()->registrar($request, ['sem_prova_js' => 40], false);

        $this->assertSame($agora, $loja->get($chave)['sem_prova_js']['em']);

        // Renovado aos 8 minutos: ainda conta aos 35 (venceria aos 30 sem a renovacao).
        $this->travel(27)->minutes();
        $this->assertSame(NivelDeRisco::Medio, $this->risco()->nivel($request));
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

        $this->app['router']->get('/painel/{id}', fn () => 'ok');
        $semNome = Request::create('/painel/token-secreto', 'GET');
        $semNome->setRouteResolver(fn () => $this->app['router']->getRoutes()->match($semNome));
        $this->assertSame('painel/{id}', Contexto::de($semNome)->rota);

        Event::assertDispatched(AutomacaoSuspeita::class, function (AutomacaoSuspeita $e) use ($sessao) {
            return $e->contexto->usuarioId === 7
                && preg_match('/^[0-9a-f]{32}$/', (string) $e->contexto->sessao) === 1
                && $e->contexto->sessao !== $sessao->getId()
                && $e->contexto->rota === 'painel.inicio'
                && $e->observacao === true;
        });
    }
}
