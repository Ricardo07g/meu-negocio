<?php

declare(strict_types=1);

namespace Tests\Feature\Caixa;

use App\Enums\{StatusCaixa, TipoFormaPagamento};
use App\Modules\Caixa\Models\{BaixaPagamento, Caixa};
use App\Modules\Caixa\Services\{CaixaService, MovimentacaoDiaService, NavegacaoCaixaService, ResumoDiaService};
use App\Modules\Conta\Models\{Conta, Lancamento};
use Carbon\{Carbon, CarbonImmutable};
use Database\Factories\{DespesaFactory, PagamentoFactory, ParcelaDespesaFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O caixa e do dia de quem trabalha, em Brasilia — nao do relogio do servidor (UTC).
 *
 * As 22h de Brasilia ja e 01h do dia seguinte em UTC. Sem o fuso local, a venda em
 * dinheiro da noite procurava o caixa de amanha e era recusada por "caixa fechado", a
 * tela abria no dia seguinte e o recebimento das 22h sumia do dia em que aconteceu.
 */
class CaixaNoFusoLocalTest extends TestCase
{
    use RefreshDatabase;

    /** 22h de 22/12 em Sao Paulo. */
    private const NOITE_EM_UTC = '2026-12-23 01:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.fuso_local' => 'America/Sao_Paulo']);
        Carbon::setTestNow(CarbonImmutable::parse(self::NOITE_EM_UTC, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function abrirCaixa(array $contexto, string $data): Caixa
    {
        return Caixa::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'conta_id' => Conta::where('empresa_id', $contexto['empresa']->id)->where('eh_caixa_padrao', true)->value('id'),
            'data' => $data,
            'saldo_abertura' => 0,
            'status' => StatusCaixa::Aberto,
        ]);
    }

    private function receberEmDinheiro(array $contexto, float $valor): BaixaPagamento
    {
        $pagamento = PagamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'valor_total' => $valor,
        ]);
        $parcela = ParcelaPagamentoFactory::new()->pendente()->create([
            'pagamento_id' => $pagamento->id,
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'numero' => 1,
            'total' => 1,
            'valor' => $valor,
            'data_vencimento' => '2026-12-22',
        ]);

        return app(CaixaService::class)->darBaixaParcelaPagamento(
            parcela: $parcela,
            valor: $valor,
            forma: $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Dinheiro),
        );
    }

    public function test_as_22h_a_tela_do_caixa_abre_no_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->abrirCaixa($contexto, '2026-12-22');

        $resposta = $this->get(route('caixas.index'))->assertOk();

        $this->assertSame('2026-12-22', $resposta->viewData('dataSelecionada')->toDateString());
        $this->assertNotNull($resposta->viewData('caixa'), 'O caixa aberto hoje (dia local) tem que aparecer.');
    }

    public function test_venda_em_dinheiro_as_22h_usa_o_caixa_aberto_hoje(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $caixa = $this->abrirCaixa($contexto, '2026-12-22');

        $baixa = $this->receberEmDinheiro($contexto, 80.00);

        $this->assertSame($caixa->id, $baixa->caixa_id, 'A baixa entra no caixa do dia local, sem recusar por "caixa fechado".');
        $lancamento = Lancamento::where('baixa_pagamento_id', $baixa->id)->firstOrFail();
        $this->assertSame('2026-12-22', $lancamento->data->toDateString(), 'O lançamento da gaveta é do dia local.');
    }

    public function test_recebimento_das_22h_aparece_no_dia_em_que_aconteceu_com_a_hora_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->abrirCaixa($contexto, '2026-12-22');
        $this->receberEmDinheiro($contexto, 80.00);

        $dia = app(MovimentacaoDiaService::class)->doDia('2026-12-22');
        $this->assertCount(1, $dia['linhas']);
        $this->assertSame(80.00, $dia['totalEntradas']);
        $this->assertSame([], app(MovimentacaoDiaService::class)->doDia('2026-12-23')['linhas'], 'Não vaza para o dia seguinte.');

        $this->assertSame(80.00, app(ResumoDiaService::class)->porForma('2026-12-22')['totalRecebido']);

        $this->get(route('caixas.index', ['data' => '2026-12-22']))
            ->assertOk()
            ->assertSee('22:00');
    }

    public function test_estorno_e_despesa_da_noite_ficam_no_dia_local(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->abrirCaixa($contexto, '2026-12-22');
        $baixa = $this->receberEmDinheiro($contexto, 80.00);

        // 22h30 em Brasilia: estorna a venda e paga uma despesa em dinheiro.
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-23 01:30:00', 'UTC'));
        app(CaixaService::class)->estornarPagamento($baixa->parcela->pagamento);
        $despesa = DespesaFactory::new()->create(['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id, 'valor_total' => 30]);
        $parcelaDespesa = ParcelaDespesaFactory::new()->pendente()->create([
            'despesa_id' => $despesa->id, 'rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id,
            'numero' => 1, 'total' => 1, 'valor' => 30,
        ]);
        app(CaixaService::class)->darBaixaParcelaDespesa(
            parcela: $parcelaDespesa,
            valor: 30.00,
            forma: $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Dinheiro),
        );

        $dia = app(MovimentacaoDiaService::class)->doDia('2026-12-22');
        $this->assertSame(80.00, $dia['totalEntradas']);
        $this->assertSame(110.00, $dia['totalSaidas'], 'Estorno (80) e despesa (30) da noite saem no dia em que aconteceram.');
        $this->assertSame([], app(MovimentacaoDiaService::class)->doDia('2026-12-23')['linhas']);

        $porForma = app(ResumoDiaService::class)->porForma('2026-12-22');
        $this->assertSame(80.00, $porForma['totalRecebido']);
        $this->assertSame(80.00, $porForma['totalEstornado']);

        $estorno = Lancamento::where('categoria', 'estorno')->firstOrFail();
        $this->assertSame('2026-12-22', $estorno->data->toDateString());
    }

    public function test_sangria_em_caixa_de_ontem_esquecido_aberto_fica_no_dia_do_caixa(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $ontem = $this->abrirCaixa($contexto, '2026-12-21');

        $sangria = app(CaixaService::class)->registrarSangria($ontem, 50.00, 'Troco para o banco');

        $this->assertSame('2026-12-21', $sangria->data->toDateString(), 'O saldo e a linha do tempo do caixa de 21 contam a sangria.');
    }

    public function test_data_digitada_sem_zero_na_url_abre_o_dia(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->get(route('caixas.index', ['data' => '2026-12-1']))->assertOk();

        $this->assertSame('2026-12-01', $resposta->viewData('dataSelecionada')->toDateString());
    }

    public function test_as_22h_nao_abre_caixa_de_amanha(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->post(route('caixas.store'), ['data' => '2026-12-23', 'saldo_abertura' => 0])
            ->assertSessionHasErrors('data');

        $this->assertSame(0, Caixa::where('empresa_id', $contexto['empresa']->id)->count());
    }

    public function test_seta_do_caixa_acha_o_dia_local_do_recebimento_da_noite(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->abrirCaixa($contexto, '2026-12-22');
        $this->receberEmDinheiro($contexto, 80.00);
        Caixa::query()->delete(); // so a baixa marca o dia

        $navegacao = app(NavegacaoCaixaService::class);

        $this->assertSame('2026-12-22', $navegacao->anterior('2026-12-23'));
        $this->assertNull($navegacao->proximo('2026-12-22'), 'Hoje (local) é o fim da navegação.');
        $this->assertSame('2026-12-22', $navegacao->proximo('2026-12-20'));
    }
}
