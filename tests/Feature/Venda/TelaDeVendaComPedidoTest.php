<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{StatusCaixa, TipoFormaPagamento};
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Support\Relogio;
use Database\Factories\{AgendamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * Voltar a tela de venda com um pedido de desconto em aberto (ADR-0040): a venda volta inteira, no
 * mesmo estado. Travar, esperar e salvar sao do JS e se provam por clique real; aqui, que a tela
 * entrega o pedido certo a pessoa certa.
 */
class TelaDeVendaComPedidoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private const AVISO = 'Você tem um pedido de desconto em andamento';

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarLoja();
    }

    public function test_pedido_pendente_devolve_a_venda_preenchida(): void
    {
        $pedido = $this->pedidoDoVendedor($this->vendaDeProduto(['observacao' => 'Entregar embrulhado']));

        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertViewHas('pedido', fn (?array $p) => $p !== null && $p['id'] === $pedido->id && $p['situacao'] === 'pendente' && $p['segundos_restantes'] > 0)
            ->assertViewHas('itensOld', fn (array $itens) => array_map(fn ($i) => [$i['produto_id'], $i['quantidade'], $i['valor_cobrado']], $itens) === [
                [$this->shampoo->id, 2, 90.0], [$this->mascara->id, 1, 30.0],
            ])
            ->assertViewHas('clienteSelecionado', fn (?array $c) => ($c['nome'] ?? null) === 'Maria Souza')
            ->assertSee('recebimentosOld: [{"forma_pagamento_id":'.$this->forma().',"valor":210}]', false)
            ->assertSee('value="Entregar embrulhado"', false)
            ->assertDontSee(self::AVISO);
    }

    public function test_pedido_aprovado_volta_com_quem_aprovou(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id));
        $this->entrarComo($this->vendedor);

        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertViewHas('pedido', fn (?array $p) => $p !== null && $p['situacao'] === 'aprovado' && $p['aprovador'] === $this->gerente->nome)
            ->assertViewHas('itensOld', fn (array $itens) => count($itens) === 2);
    }

    /** Parcela editada a mao faz parte da foto: se a tela a recalculasse, a aprovacao nao serviria. */
    public function test_parcelas_editadas_voltam_como_estavam(): void
    {
        $vencimento = now()->addDays(30);
        $parcelas = [
            ['numero' => 1, 'total' => 2, 'valor' => '150.00', 'data_vencimento' => $vencimento->format('Y-m-d'), 'mes_referencia' => $vencimento->format('Y-m')],
            ['numero' => 2, 'total' => 2, 'valor' => '60.00', 'data_vencimento' => $vencimento->copy()->addDays(45)->format('Y-m-d'), 'mes_referencia' => $vencimento->copy()->addDays(45)->format('Y-m')],
        ];
        $this->pedidoDoVendedor($this->vendaDeProduto([
            'recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::Crediario), 'valor' => 210]],
            'numero_parcelas' => 2,
            'primeiro_vencimento' => $vencimento->format('Y-m-d'),
            'forma_recebimento_prazo' => 'carne',
            'parcelas' => $parcelas,
        ]));

        $html = (string) $this->get(route('vendas.create'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/parcelasOld: (\[.*\]),\n/', $html, $achado));
        $this->assertEquals($parcelas, json_decode($achado[1], true));
    }

    public function test_servico_em_etapas_volta_com_as_sessoes(): void
    {
        $venda = $this->vendaDeEtapas();
        $this->pedidoDoVendedor($venda);

        $this->get(route('vendas.create'))
            ->assertOk()
            ->assertViewHas('servicoOld', fn ($s) => $s?->id === $venda['servico_id'])
            ->assertSee('oldDatas: ["'.$venda['datas'][0].'","'.$venda['datas'][1].'"]', false)
            ->assertSee('id="valorTotal"', false)
            ->assertSee('value="180"', false);
    }

    public function test_servico_unico_volta_com_dia_horario_e_valor(): void
    {
        $venda = $this->vendaDeServicoUnico(['horario' => '15:30']);
        $this->pedidoDoVendedor($venda);

        $this->get(route('vendas.create'))->assertOk()
            ->assertViewHas('servicoOld', fn ($s) => $s?->id === $venda['servico_id'])
            ->assertSee('value="'.$venda['data'].'"', false)
            ->assertSee('id="horarioUnico" class="form-control " value="15:30"', false)
            ->assertSee('value="90"', false);
    }

    public function test_horario_de_cada_sessao_volta_como_foi_enviado(): void
    {
        $this->pedidoDoVendedor($this->vendaDeEtapas(['horario' => '14:00', 'horarios' => ['16:00', '']]));

        $this->get(route('vendas.create'))->assertOk()
            ->assertSee('oldHorarios: ["16:00",null]', false)
            ->assertSee('id="horario" class="form-control " value="14:00"', false);
    }

    public function test_a_venda_restaurada_nao_vaza_para_a_tela_seguinte(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->get(route('vendas.create'))->assertOk()->assertSessionMissing('_old_input');
        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id))->assertOk();

        $this->get(route('vendas.create'))->assertOk()
            ->assertViewHas('pedido', null)
            ->assertViewHas('itensOld', [])
            ->assertViewHas('clienteSelecionado', null)
            ->assertDontSee(self::AVISO);
    }

    public function test_pedido_vencido_nao_volta(): void
    {
        $this->pedidoDoVendedor();
        $this->travel(16)->minutes();

        $this->get(route('vendas.create'))->assertOk()->assertViewHas('pedido', null)->assertViewHas('itensOld', [])->assertDontSee(self::AVISO);
    }

    public function test_pedido_de_outra_pessoa_nao_aparece(): void
    {
        $this->pedidoDoVendedor();

        foreach ([$this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor'), $this->loja['usuario']] as $outraPessoa) {
            $this->entrarComo($outraPessoa);
            $this->get(route('vendas.create'))->assertOk()
                ->assertViewHas('pedido', null)->assertViewHas('itensOld', [])->assertViewHas('clienteSelecionado', null)->assertDontSee(self::AVISO);
        }
    }

    /** "Nova Venda" com um pedido esperando: venda em branco para o proximo cliente, e o caminho de volta. */
    public function test_nova_venda_abre_em_branco_com_o_caminho_do_pedido(): void
    {
        $this->pedidoDoVendedor();
        $matriz = $this->loja['empresa']->id;

        $this->get(route('vendas.index'))->assertOk()->assertSee('href="'.route('vendas.create', ['nova' => 1]).'"', false);
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('vendas.create', ['nova' => 1]).'"', false);

        $this->get(route('vendas.create', ['nova' => 1]))->assertOk()
            ->assertViewHas('pedido', null)->assertViewHas('itensOld', [])->assertViewHas('clienteSelecionado', null)
            ->assertSee(self::AVISO)->assertSee('href="'.route('vendas.create', ['empresa_id' => $matriz]).'"', false);

        $this->get(route('vendas.create', ['empresa_id' => $matriz]))->assertOk()->assertViewHas('pedido', fn (?array $p) => $p !== null);
    }

    /** A aprovada que nao gravou volta aprovada, mesmo que a tela tenha sido aberta por "Nova Venda". */
    public function test_erro_ao_salvar_a_aprovada_volta_aprovada_mesmo_aberta_por_nova_venda(): void
    {
        $venda = $this->vendaDeProduto(['recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::Dinheiro), 'valor' => 210]]]);
        $this->entrarComo($this->vendedor);
        $caixa = app(CaixaService::class)->abrir(0, Relogio::hoje());
        $pedido = $this->pedidoDoVendedor($venda);
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);
        $caixa->forceFill(['status' => StatusCaixa::Fechado])->save();

        $this->from(route('vendas.create', ['nova' => 1]))->followingRedirects()
            ->post(route('vendas.store'), $venda + ['aprovacao_id' => $pedido->id])->assertOk()
            ->assertSee('É necessário abrir o caixa de hoje')
            ->assertViewHas('pedido', fn (?array $p) => $p !== null && $p['situacao'] === 'aprovado')
            ->assertViewHas('itensOld', fn (array $itens) => count($itens) === 2)
            ->assertDontSee(self::AVISO);
    }

    public function test_na_cobranca_nada_muda(): void
    {
        $this->pedidoDoVendedor();
        $atendimento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $this->loja['rede']->id,
            'empresa_id' => $this->loja['empresa']->id,
            'cliente_id' => $this->cliente->id,
            'servico_id' => ServicoFactory::new()->avulso()->create(['rede_id' => $this->loja['rede']->id, 'valor' => 150])->id,
            'atendente_id' => $this->vendedor->id,
        ]);

        $this->get(route('vendas.create', ['agendamento' => $atendimento->id]))->assertOk()
            ->assertSee('data-cobranca', false)
            ->assertViewHas('pedido', null)->assertViewHas('itensOld', [])->assertDontSee(self::AVISO);
    }

    public function test_em_outra_unidade_so_o_aviso_com_o_caminho(): void
    {
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $this->vendedor->empresas()->attach($filial->id, ['rede_id' => $this->loja['rede']->id]);
        $this->pedidoDoVendedor();
        $matriz = $this->loja['empresa']->id;
        $this->entrarComo($this->vendedor, [$matriz, $filial->id]);

        $this->get(route('vendas.create', ['empresa_id' => $filial->id]))->assertOk()
            ->assertViewHas('pedido', null)->assertViewHas('itensOld', [])
            ->assertSee(self::AVISO)->assertSee('Abrir o pedido')
            ->assertSee('href="'.route('vendas.create', ['empresa_id' => $matriz]).'"', false);

        $this->get(route('vendas.create', ['empresa_id' => $matriz]))->assertOk()
            ->assertViewHas('pedido', fn (?array $p) => $p !== null)->assertDontSee(self::AVISO);

        // Sem uma unidade escolhida, a venda volta na unidade do pedido.
        $this->get(route('vendas.create', ['empresa_id' => 'todas']))->assertOk()
            ->assertViewHas('pedido', fn (?array $p) => $p !== null)
            ->assertSee('<option value="'.$matriz.'" selected', false);
    }

    public function test_sem_acesso_a_unidade_do_pedido_nada_aparece(): void
    {
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $this->pedidoDoVendedor();
        $this->vendedor->empresas()->sync([$filial->id => ['rede_id' => $this->loja['rede']->id]]);
        $this->vendedor->forceFill(['empresa_id' => $filial->id])->saveQuietly();
        $this->entrarComo($this->vendedor, [$filial->id]);

        $this->get(route('vendas.create'))->assertOk()->assertViewHas('pedido', null)->assertViewHas('itensOld', [])->assertDontSee(self::AVISO);
    }

    public function test_erro_de_outra_venda_mantem_o_que_foi_digitado_e_avisa(): void
    {
        $this->pedidoDoVendedor();

        $this->withSession(['_old_input' => [
            'tipo_venda' => 'produto',
            'itens' => [['produto_id' => $this->mascara->id, 'quantidade' => 5, 'valor_cobrado' => '30.00']],
        ]])->get(route('vendas.create'))->assertOk()
            ->assertViewHas('pedido', null)
            ->assertViewHas('itensOld', fn (array $itens) => count($itens) === 1 && $itens[0]['quantidade'] === 5)
            ->assertSee(self::AVISO)->assertSee('Abrir o pedido');
    }

    /** A gravacao falhou por outro motivo (caixa, horario): a aprovacao segue valendo e a tela tambem. */
    public function test_erro_ao_salvar_a_venda_aprovada_volta_aprovada(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id));
        $this->entrarComo($this->vendedor);

        session(['_old_input' => $this->vendaDeProduto() + ['aprovacao_id' => (string) $pedido->id]]);

        $this->get(route('vendas.create'))->assertOk()
            ->assertViewHas('pedido', fn (?array $p) => $p !== null && $p['situacao'] === 'aprovado')
            ->assertDontSee(self::AVISO);
    }
}
