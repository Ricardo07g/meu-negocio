<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{SituacaoAprovacaoDesconto as Situacao, StatusCaixa, StatusPagamento, TipoFormaPagamento};
use App\Exceptions\NegocioException;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Caixa\Models\BaixaPagamento;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Pagamento\Models\{Pagamento, ParcelaPagamento};
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaEtapas, VendaProduto};
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Support\Relogio;
use Carbon\CarbonImmutable;
use Database\Factories\{AgendamentoFactory, ClienteFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * Acima do limite, a venda so grava com a aprovacao DAQUELA venda (spec 2026-12-22, secoes 10 e 13):
 * mesma pessoa, mesma unidade, mesmos itens, valores e pagamento, uma vez so e dentro do prazo.
 * Toda recusa confere que nada nasceu: venda, estoque, agendamento, titulo.
 */
class VendaComAprovacaoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private const MUDOU = 'A venda mudou depois da aprovação. Peça a aprovação de novo.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'));
        $this->montarLoja();
    }

    /** @param array<string, mixed>|null $venda */
    private function aprovado(?array $venda = null): AprovacaoDeDesconto
    {
        $pedido = $this->pedidoDoVendedor($venda);
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);

        return $pedido->fresh();
    }

    /** @param array<string, mixed>|null $venda */
    private function vender(?AprovacaoDeDesconto $com, ?array $venda = null): TestResponse
    {
        return $this->post(route('vendas.store'), ($venda ?? $this->vendaDeProduto()) + ['aprovacao_id' => $com?->id]);
    }

    private function assertVendeuCom(TestResponse $resposta, AprovacaoDeDesconto $pedido, float $cobrado): Pagamento
    {
        $resposta->assertSessionMissing('erro')->assertSessionHasNoErrors()->assertRedirect(route('vendas.index'));

        $titulo = Pagamento::withoutGlobalScopes()->sole();
        $this->assertEquals($cobrado, (float) $titulo->valor_total);

        $pedido->refresh();
        $this->assertSame(Situacao::Usado, $pedido->situacao);
        $this->assertSame($titulo->id, $pedido->pagamento_id);
        $this->assertTrue($pedido->usado_em->equalTo(now()));
        $this->assertNull($pedido->formulario);
        $this->assertSame(1, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::UsouAprovacaoDeDesconto->value)->count());

        return $titulo;
    }

    private function assertNadaNasceu(): void
    {
        $this->assertSame(0, Pagamento::withoutGlobalScopes()->count(), 'titulo');
        $this->assertSame(0, VendaProduto::withoutGlobalScopes()->count(), 'venda de produto');
        $this->assertSame(0, VendaEtapas::withoutGlobalScopes()->count(), 'venda em etapas');
        $this->assertSame(0, Agendamento::withoutGlobalScopes()->count(), 'agendamento');
        $this->assertSame(0, MovimentoEstoque::withoutGlobalScopes()->count(), 'estoque');
        $this->assertSame(10, (int) $this->shampoo->fresh()->quantidade, 'quantidade');
    }

    // ── A venda aprovada grava ────────────────────────────────────────────

    public function test_produto_aprovado_grava_com_o_valor_cobrado(): void
    {
        $pedido = $this->aprovado();

        $titulo = $this->assertVendeuCom($this->vender($pedido), $pedido, 210);

        $this->assertEquals(230.00, (float) $titulo->valor_tabela);
        $this->assertSame($this->vendedor->id, $titulo->vendedor_id);
        $this->assertSame(8, (int) $this->shampoo->fresh()->quantidade);
    }

    public function test_servico_unico_aprovado_grava(): void
    {
        $venda = $this->vendaDeServicoUnico();
        $pedido = $this->aprovado($venda);

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 90);
        $this->assertSame(1, Agendamento::count());
    }

    public function test_etapas_aprovadas_gravam(): void
    {
        $venda = $this->vendaDeEtapas();
        $pedido = $this->aprovado($venda);

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 180);
        $this->assertSame(2, Agendamento::count());
    }

    public function test_cartao_em_tres_vezes_aprovado_grava(): void
    {
        $venda = $this->vendaDeProduto(['recebimentos' => [
            ['forma_pagamento_id' => $this->forma(TipoFormaPagamento::CartaoCredito), 'valor' => 150, 'parcelas_cartao' => 3],
            ['forma_pagamento_id' => $this->forma(), 'valor' => 60],
        ]]);
        $pedido = $this->aprovado($venda);

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 210);
        $this->assertSame(3, (int) BaixaPagamento::whereNotNull('parcelas_cartao')->sole()->parcelas_cartao);
    }

    public function test_crediario_com_parcelas_editadas_grava(): void
    {
        $venda = $this->crediario([[100, '2027-01-10'], [110, '2027-02-20']]);
        $pedido = $this->aprovado($venda);

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 210);
        $this->assertSame(['100.00', '110.00'], ParcelaPagamento::orderBy('numero')->pluck('valor')->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all());
    }

    /** A aprovacao pode sair depois da meia-noite: a vista vence "hoje", e isso nao e mudar a venda. */
    public function test_aprovada_na_virada_do_dia_grava(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 23:55:00', 'UTC'));
        $venda = $this->vendaDeProduto();
        $pedido = $this->aprovado($venda);
        $this->travel(10)->minutes();

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 210);
    }

    public function test_observacao_pode_mudar_depois_da_aprovacao(): void
    {
        $pedido = $this->aprovado();

        $this->assertVendeuCom($this->vender($pedido, $this->vendaDeProduto(['observacao' => 'Entregar em casa'])), $pedido, 210);
    }

    // ── Recusas ───────────────────────────────────────────────────────────

    public function test_sem_aprovacao_a_venda_acima_do_limite_e_recusada(): void
    {
        $this->entrarComo($this->vendedor);

        $this->vender(null)->assertSessionHas('erro', 'O desconto desta venda é de R$ 20,00 (8,7%) e passa do seu limite de 5% (até R$ 11,50). Ajuste os valores ou peça a aprovação do desconto.');

        $this->assertNadaNasceu();
    }

    public function test_qualquer_mudanca_na_venda_e_recusada(): void
    {
        $outroCliente = ClienteFactory::new()->create(['rede_id' => $this->loja['rede']->id])->id;
        $shampoo = fn (int $qtd, float $cobrado): array => ['produto_id' => $this->shampoo->id, 'quantidade' => $qtd, 'valor_cobrado' => $cobrado];
        $mascara = fn (float $cobrado): array => ['produto_id' => $this->mascara->id, 'quantidade' => 1, 'valor_cobrado' => $cobrado];
        $pix = fn (float $valor): array => ['recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => $valor]]];

        $mudancas = [
            'item trocado' => ['itens' => [$shampoo(2, 90), ['produto_id' => $this->mascara->id, 'quantidade' => 2, 'valor_cobrado' => 15]]],
            'quantidade' => ['itens' => [$shampoo(3, 90), $mascara(30)]] + $pix(300),
            'preco' => ['itens' => [$shampoo(2, 85), $mascara(30)]] + $pix(200),
            'cliente' => ['cliente_id' => $outroCliente],
            'sem cliente' => ['cliente_id' => null],
            'data' => ['data' => '2026-12-20'],
            'forma de pagamento' => ['recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::CartaoDebito), 'valor' => 210]]],
        ];

        foreach ($mudancas as $qual => $mudanca) {
            $pedido = $this->aprovado();
            $resposta = $this->vender($pedido, $this->vendaDeProduto($mudanca));
            $this->assertSame(self::MUDOU, session('erro'), $qual);
            $resposta->assertRedirect();
            $this->assertSame(Situacao::Cancelado, $pedido->fresh()->situacao, $qual);
            $this->assertNadaNasceu();
        }
    }

    public function test_mudar_o_horario_do_servico_e_recusado(): void
    {
        $venda = $this->vendaDeServicoUnico();
        $pedido = $this->aprovado($venda);

        $this->vender($pedido, ['horario' => '11:00'] + $venda)->assertSessionHas('erro', self::MUDOU);

        $this->assertNadaNasceu();
    }

    public function test_trocar_o_cliente_ou_o_profissional_do_servico_aprovado_e_recusado(): void
    {
        $this->vendedor->forceFill(['atende' => true])->save();
        $mudancas = [
            'cliente' => ['cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->loja['rede']->id])->id],
            'profissional' => ['atendente_id' => $this->vendedor->id],
        ];

        foreach (['vendaDeServicoUnico', 'vendaDeEtapas'] as $tipo) {
            foreach ($mudancas as $qual => $mudanca) {
                $venda = $this->{$tipo}();
                $pedido = $this->aprovado($venda);

                $this->vender($pedido, $mudanca + $venda);

                $this->assertSame(self::MUDOU, session('erro'), "{$tipo}: {$qual}");
                $this->assertSame(Situacao::Cancelado, $pedido->fresh()->situacao, "{$tipo}: {$qual}");
                $this->assertNadaNasceu();
            }
        }
    }

    /** O que se aprova e o que se agenda: as sessoes e os horarios vem em lista, um para cada data. */
    public function test_sessoes_fora_de_ordem_no_formulario_sao_recusadas(): void
    {
        $venda = $this->vendaDeEtapas();
        [$primeira, $segunda] = $venda['datas'];
        $this->entrarComo($this->vendedor);

        $this->pedirAprovacao(['datas' => [0 => $primeira, 7 => $segunda], 'horarios' => [0 => '10:00', 1 => '10:00', 7 => '16:00']] + $venda)
            ->assertUnprocessable()->assertJsonValidationErrors(['datas', 'horarios']);
        $this->post(route('vendas.store'), ['datas' => [0 => $primeira, 7 => $segunda]] + $venda)->assertSessionHasErrors('datas');

        $this->assertSame(0, AprovacaoDeDesconto::count());
        $this->assertNadaNasceu();
    }

    /** O horario que cada sessao ganha na agenda e o mesmo que quem aprovou leu. */
    public function test_etapas_com_horario_por_sessao_gravam_como_aprovadas(): void
    {
        $venda = $this->vendaDeEtapas(['horarios' => ['16:00', null]]);
        $pedido = $this->aprovado($venda);

        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 180);

        $this->assertSame(['2026-12-25 16:00', '2027-01-01 10:00'], $pedido->foto['servico']['sessoes']);
        $this->assertSame($pedido->foto['servico']['sessoes'], Agendamento::orderBy('inicio')->get()->map(fn (Agendamento $a): string => $a->inicio->format('Y-m-d H:i'))->all());
    }

    /** Depois da tentativa adulterada, nem a venda original passa. */
    public function test_mudar_a_venda_derruba_a_aprovacao(): void
    {
        $pedido = $this->aprovado();
        $this->vender($pedido, $this->vendaDeProduto(['cliente_id' => null]))->assertSessionHas('erro', self::MUDOU);

        $this->vender($pedido)->assertSessionHas('erro', 'Este desconto não está aprovado.');

        $this->assertNadaNasceu();
    }

    public function test_preco_do_cadastro_mudou_depois_do_pedido(): void
    {
        $pedido = $this->aprovado();
        $this->shampoo->update(['valor_venda' => 120]);

        $this->vender($pedido)->assertSessionHas('erro', 'Os preços do cadastro mudaram depois do pedido. Peça a aprovação de novo.');

        $this->assertSame(Situacao::Cancelado, $pedido->fresh()->situacao);
        $this->assertNadaNasceu();
    }

    public function test_aprovacao_de_outro_vendedor_nao_serve(): void
    {
        $pedido = $this->aprovado();
        $this->entrarComo($this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor'));

        $this->vender($pedido)->assertSessionHas('erro', 'Aprovação não encontrada para esta venda.');

        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao, 'Quem nao e dono nao derruba a aprovacao dos outros.');
        $this->assertNadaNasceu();
    }

    public function test_aprovacao_de_outra_unidade_nao_serve(): void
    {
        $pedido = $this->aprovado();
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $pedido->forceFill(['empresa_id' => $filial->id])->save();

        $this->vender($pedido)->assertSessionHas('erro', 'Aprovação não encontrada para esta venda.');

        $this->assertNadaNasceu();
    }

    public function test_aprovacao_inexistente_nao_serve(): void
    {
        $this->entrarComo($this->vendedor);

        $this->post(route('vendas.store'), $this->vendaDeProduto(['aprovacao_id' => 999999]))->assertSessionHas('erro', 'Aprovação não encontrada para esta venda.');
        $this->post(route('vendas.store'), $this->vendaDeProduto(['aprovacao_id' => 'abc']))->assertSessionHasErrors('aprovacao_id');

        $this->assertNadaNasceu();
    }

    public function test_aprovacao_vencida_nao_serve(): void
    {
        $pedido = $this->aprovado();
        $this->travel(15)->minutes();

        $this->vender($pedido)->assertSessionHas('erro', 'A aprovação venceu. Peça de novo.');

        $this->assertSame(Situacao::Vencido, $pedido->fresh()->situacao);
        $this->assertNadaNasceu();
    }

    public function test_pedido_sem_aprovacao_nao_serve(): void
    {
        foreach ([Situacao::Pendente, Situacao::Recusado, Situacao::Cancelado] as $situacao) {
            $pedido = $this->pedidoDoVendedor();
            $pedido->forceFill(['situacao' => $situacao])->save();

            $this->vender($pedido);
            $this->assertSame('Este desconto não está aprovado.', session('erro'), $situacao->value);
            $this->assertSame($situacao, $pedido->fresh()->situacao);
            $this->assertNadaNasceu();
        }
    }

    public function test_mesma_aprovacao_nao_grava_duas_vendas(): void
    {
        $pedido = $this->aprovado();
        $this->vender($pedido)->assertSessionHas('sucesso');

        $this->vender($pedido)->assertSessionHas('erro', 'Esta aprovação já foi usada em outra venda.');

        $this->assertSame(1, Pagamento::count());
        $this->assertSame(1, VendaProduto::count());
        $this->assertSame(8, (int) $this->shampoo->fresh()->quantidade);
    }

    /** Dois envios ao mesmo tempo passam os dois pelo `conferir`: quem decide e o UPDATE condicional. */
    public function test_uso_condicional_recusa_a_segunda(): void
    {
        $pedido = $this->aprovado();
        $lidaAntes = $this->pedido($pedido->id);
        $servico = app(AprovacoesDeDesconto::class);
        $servico->usar($pedido);

        $this->expectException(NegocioException::class);
        $this->expectExceptionMessage('Esta aprovação já foi usada em outra venda.');

        $servico->usar($lidaAntes);
    }

    public function test_uso_condicional_recusa_a_que_venceu_no_caminho(): void
    {
        $pedido = $this->aprovado();
        $this->travel(15)->minutes();

        $this->expectExceptionMessage('A aprovação venceu. Peça de novo.');

        app(AprovacoesDeDesconto::class)->usar($pedido);
    }

    // ── O que nao gasta a aprovacao ───────────────────────────────────────

    public function test_falha_na_gravacao_devolve_a_aprovacao(): void
    {
        $venda = $this->vendaDeServicoUnico();
        $pedido = $this->aprovado($venda);
        $ocupado = AgendamentoFactory::new()->create([
            'rede_id' => $this->loja['rede']->id, 'empresa_id' => $this->loja['empresa']->id, 'cliente_id' => $this->cliente->id,
            'atendente_id' => $this->loja['usuario']->id, 'inicio' => '2026-12-25 10:00', 'fim' => '2026-12-25 10:30',
        ]);

        $this->vender($pedido, $venda)->assertSessionHas('erro', 'Conflito de horário: o profissional já possui agendamento neste período.');
        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
        $this->assertSame(0, Pagamento::count());

        $ocupado->forceDelete();
        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 90);
    }

    public function test_venda_dentro_do_limite_nao_gasta_a_aprovacao_de_outra(): void
    {
        $pedido = $this->aprovado();
        $semDesconto = $this->vendaDeProduto([
            'itens' => [['produto_id' => $this->mascara->id, 'quantidade' => 1, 'valor_cobrado' => 30]],
            'recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 30]],
        ]);

        $this->vender($pedido, $semDesconto)->assertSessionHas('sucesso');

        // Outra venda, que nem tem o que aprovar: a aprovada continua esperando ser salva.
        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
        $this->assertNull($pedido->fresh()->pagamento_id);
    }

    /** O limite subiu depois do pedido: a venda cabe nele, mas e a mesma que foi aprovada. */
    public function test_limite_maior_depois_da_aprovacao_grava_e_gasta_a_aprovacao(): void
    {
        $pedido = $this->aprovado();
        $this->garantirRole('Vendedor', $this->loja['rede'])->forceFill(['limite_desconto' => 15])->save();
        $this->entrarComo($this->vendedor);

        $this->assertVendeuCom($this->vender($pedido), $pedido, 210);

        $this->get(route('vendas.create'))->assertOk()->assertViewHas('pedido', null)->assertViewHas('itensOld', []);
        $this->vender($pedido)->assertSessionHas('erro', 'Esta aprovação já foi usada em outra venda.');
        $this->assertSame(1, VendaProduto::count());
    }

    /** O preco do cadastro caiu e a venda cabe no limite: grava sem a aprovacao, que se encerra junto. */
    public function test_preco_menor_no_cadastro_grava_dentro_do_limite_e_encerra_a_aprovacao(): void
    {
        $pedido = $this->aprovado();
        $this->shampoo->update(['valor_venda' => 92]);

        $this->vender($pedido)->assertSessionHas('sucesso');

        $pedido->refresh();
        $this->assertSame(Situacao::Cancelado, $pedido->situacao);
        $this->assertNull($pedido->pagamento_id);
        $this->assertNull(Pagamento::sole()->aprovacaoDeDesconto);
        $this->get(route('vendas.create'))->assertOk()->assertViewHas('pedido', null)->assertViewHas('itensOld', []);
        $this->vender($pedido)->assertSessionHas('sucesso');
    }

    /** A baixa falha depois de gastar a aprovacao e criar o titulo: tudo volta, e a venda grava depois. */
    #[DataProvider('tipos')]
    public function test_falha_ao_dar_baixa_devolve_a_aprovacao(string $tipo, float $cobrado): void
    {
        $venda = $this->{$tipo}();
        $pedido = $this->aprovado($venda);
        $falhar = true;
        BaixaPagamento::creating(function () use (&$falhar): void {
            if ($falhar) {
                throw new NegocioException('Falhou na baixa.');
            }
        });

        $this->vender($pedido, $venda)->assertSessionHas('erro', 'Falhou na baixa.');

        $pedido->refresh();
        $this->assertSame(Situacao::Aprovado, $pedido->situacao);
        $this->assertNull($pedido->usado_em);
        $this->assertNull($pedido->pagamento_id);
        $this->assertNotNull($pedido->formulario);
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::UsouAprovacaoDeDesconto->value)->count());
        $this->assertNadaNasceu();

        $falhar = false;
        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, $cobrado);
    }

    /** @return array<string, array{string, float}> */
    public static function tipos(): array
    {
        return ['produto' => ['vendaDeProduto', 210], 'servico unico' => ['vendaDeServicoUnico', 90], 'etapas' => ['vendaDeEtapas', 180]];
    }

    /** O caixa fechou entre a aprovacao e o salvar: a venda nao grava e a aprovacao continua valendo. */
    public function test_caixa_fechado_depois_da_aprovacao_nao_gasta(): void
    {
        $venda = $this->vendaDeProduto(['recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::Dinheiro), 'valor' => 210]]]);
        $this->entrarComo($this->vendedor);
        $caixa = app(CaixaService::class)->abrir(0, Relogio::hoje());
        $pedido = $this->aprovado($venda);
        $caixa->forceFill(['status' => StatusCaixa::Fechado])->save();

        $this->vender($pedido, $venda)->assertSessionHas('erro', 'É necessário abrir o caixa de hoje desta empresa para registrar vendas à vista.');
        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
        $this->assertNadaNasceu();

        $caixa->forceFill(['status' => StatusCaixa::Aberto])->save();
        $this->assertVendeuCom($this->vender($pedido, $venda), $pedido, 210);
    }

    public function test_cancelar_venda_aprovada_estorna_o_cobrado_e_nao_libera_a_aprovacao(): void
    {
        $pedido = $this->aprovado();
        $titulo = $this->assertVendeuCom($this->vender($pedido), $pedido, 210);

        $this->patch(route('vendas.cancelar-produto', VendaProduto::sole()->id))->assertSessionHas('sucesso');

        $this->assertSame(StatusPagamento::Estornado, $titulo->fresh()->status);
        $this->assertEquals(0.0, $titulo->fresh()->totalRecebidoLiquido());
        $this->assertSame(10, (int) $this->shampoo->fresh()->quantidade);
        $this->assertSame(Situacao::Usado, $pedido->fresh()->situacao);
        $this->vender($pedido)->assertSessionHas('erro', 'Esta aprovação já foi usada em outra venda.');
    }

    /**
     * @param  list<array{0: float, 1: string}>  $parcelas
     * @return array<string, mixed>
     */
    private function crediario(array $parcelas): array
    {
        return $this->vendaDeProduto([
            'recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::Crediario), 'valor' => 210]],
            'numero_parcelas' => count($parcelas),
            'primeiro_vencimento' => $parcelas[0][1],
            'forma_recebimento_prazo' => 'carne',
            'parcelas' => array_map(fn (array $p, int $i): array => [
                'numero' => $i + 1, 'total' => count($parcelas), 'valor' => $p[0], 'data_vencimento' => $p[1],
                'mes_referencia' => CarbonImmutable::parse($p[1])->startOfMonth()->toDateString(),
            ], $parcelas, array_keys($parcelas)),
        ]);
    }
}
