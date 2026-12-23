<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo, TipoFormaPagamento, TipoServico};
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\{RecebimentoData, VenderEtapasData};
use App\Modules\Venda\Support\{FotoDaVenda, PagamentoDaVenda};
use App\Support\Venda\CalculoDoDesconto;
use Carbon\Carbon;
use Database\Factories\{ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A foto da venda (spec 2026-12-22, secao 10): tudo o que muda valor, quem, o que, quando e como
 * paga entra na impressao digital; o que nao muda o negocio (nome, observacao, competencia) nao.
 * E ela que amarra a aprovacao a UMA venda.
 */
class FotoDaVendaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private Cliente $cliente;

    private Produto $shampoo;

    private Produto $mascara;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRedeAutenticada();
        $rede = $this->ctx['rede']->id;
        $this->cliente = ClienteFactory::new()->create(['rede_id' => $rede, 'nome' => 'Maria Souza']);
        $this->shampoo = ProdutoFactory::new()->create(['rede_id' => $rede, 'nome' => 'Shampoo', 'valor_venda' => 45]);
        $this->mascara = ProdutoFactory::new()->create(['rede_id' => $rede, 'nome' => 'Mascara', 'valor_venda' => 80]);
    }

    private function recebimento(TipoFormaPagamento $tipo, float $valor, ?int $parcelas = null): RecebimentoData
    {
        return new RecebimentoData($this->formaPagamento($this->ctx['rede'], $tipo), $valor, $parcelas);
    }

    /** @param list<RecebimentoData>|null $recebimentos */
    private function aVista(?array $recebimentos = null): PagamentoDaVenda
    {
        return new PagamentoDaVenda(
            CondicaoPagamento::AVista,
            $recebimentos ?? [$this->recebimento(TipoFormaPagamento::Pix, 150)],
            primeiroVencimento: Carbon::parse('2026-12-24'),
        );
    }

    /** @return list<array<string, mixed>> */
    private function itens(int $qtdShampoo = 2, float $cobradoShampoo = 40): array
    {
        return [
            ['produto_id' => $this->shampoo->id, 'quantidade' => $qtdShampoo, 'valor_cobrado' => $cobradoShampoo],
            ['produto_id' => $this->mascara->id, 'quantidade' => 1, 'valor_cobrado' => 70],
        ];
    }

    /** @param list<array<string, mixed>>|null $itens */
    private function produtos(?array $itens = null, ?PagamentoDaVenda $pagamento = null, ?int $empresaId = null, ?int $clienteId = null, ?string $data = null): FotoDaVenda
    {
        return FotoDaVenda::deProdutos(
            $empresaId ?? $this->ctx['empresa']->id,
            $clienteId ?? $this->cliente->id,
            CalculoDoDesconto::deProdutos($itens ?? $this->itens()),
            $pagamento ?? $this->aVista(),
            $data,
        );
    }

    /** @param list<array<string, mixed>>|null $parcelas */
    private function carne(int $n = 2, string $primeiro = '2027-01-10', ?array $parcelas = null): PagamentoDaVenda
    {
        return new PagamentoDaVenda(
            CondicaoPagamento::APrazo,
            [$this->recebimento(TipoFormaPagamento::Pix, 150)],
            $n,
            Carbon::parse($primeiro),
            $parcelas ?? [
                ['numero' => 1, 'total' => 2, 'valor' => 75.0, 'data_vencimento' => Carbon::parse('2027-01-10'), 'mes_referencia' => Carbon::parse('2027-01-01')],
                ['numero' => 2, 'total' => 2, 'valor' => 75.0, 'data_vencimento' => Carbon::parse('2027-02-10'), 'mes_referencia' => Carbon::parse('2027-02-01')],
            ],
            FormaRecebimentoPrazo::cases()[0],
        );
    }

    public function test_guarda_o_que_a_tela_de_aprovacao_mostra_em_centavos(): void
    {
        $dados = $this->produtos()->dados();

        $this->assertSame('produto', $dados['tipo']);
        $this->assertSame($this->ctx['empresa']->id, $dados['empresa_id']);
        $this->assertSame('Maria Souza', $dados['nome_cliente']);
        $this->assertEqualsCanonicalizing([
            ['produto_id' => $this->shampoo->id, 'nome_item' => 'Shampoo', 'quantidade' => 2, 'tabela' => 9000, 'cobrado' => 8000],
            ['produto_id' => $this->mascara->id, 'nome_item' => 'Mascara', 'quantidade' => 1, 'tabela' => 8000, 'cobrado' => 7000],
        ], $dados['linhas']);
        $this->assertSame(15000, $dados['pagamento']['recebimentos'][0]['valor']);
        $this->assertNull($dados['pagamento']['carne']);
    }

    public function test_mesma_venda_em_outra_ordem_tem_a_mesma_impressao(): void
    {
        $duas = [$this->recebimento(TipoFormaPagamento::Pix, 100), $this->recebimento(TipoFormaPagamento::CartaoDebito, 50)];

        $this->assertSame(
            $this->produtos(pagamento: $this->aVista($duas))->impressao(),
            $this->produtos(array_reverse($this->itens()), $this->aVista(array_reverse($duas)))->impressao(),
        );
    }

    public function test_renomear_produto_ou_cliente_nao_muda_a_impressao(): void
    {
        $antes = $this->produtos()->impressao();
        $this->shampoo->update(['nome' => 'Shampoo 300ml']);
        $this->cliente->update(['nome' => 'Maria S. Souza']);

        $this->assertSame($antes, $this->produtos()->impressao());
    }

    public function test_a_vista_nao_depende_do_dia(): void
    {
        $ontem = new PagamentoDaVenda(CondicaoPagamento::AVista, [$this->recebimento(TipoFormaPagamento::Pix, 150)], primeiroVencimento: Carbon::parse('2026-12-23'));

        $this->assertSame($this->produtos()->impressao(), $this->produtos(pagamento: $ontem)->impressao());
    }

    public function test_cada_mudanca_na_venda_de_produto_muda_a_impressao(): void
    {
        $original = $this->produtos()->impressao();
        $outraEmpresa = $this->criarEmpresaExtra($this->ctx['rede']->id, 'Filial');
        $outroCliente = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Maria Souza']);

        $mudancas = [
            'quantidade' => $this->produtos($this->itens(qtdShampoo: 3)),
            'cobrado' => $this->produtos($this->itens(cobradoShampoo: 39.99)),
            'item a menos' => $this->produtos(array_slice($this->itens(), 0, 1)),
            'cliente' => $this->produtos(clienteId: $outroCliente->id),
            'unidade' => $this->produtos(empresaId: $outraEmpresa->id),
            'data da venda' => $this->produtos(data: '2026-12-01'),
            'forma' => $this->produtos(pagamento: $this->aVista([$this->recebimento(TipoFormaPagamento::CartaoDebito, 150)])),
            'valor do recebimento' => $this->produtos(pagamento: $this->aVista([$this->recebimento(TipoFormaPagamento::Pix, 149.99)])),
            'parcelas do cartao' => $this->produtos(pagamento: $this->aVista([$this->recebimento(TipoFormaPagamento::Pix, 150, 3)])),
            'condicao' => $this->produtos(pagamento: $this->carne()),
        ];

        foreach ($mudancas as $qual => $foto) {
            $this->assertNotSame($original, $foto->impressao(), "Mudar {$qual} tem de mudar a impressao.");
        }

        $this->shampoo->update(['valor_venda' => 50]);
        $this->assertNotSame($original, $this->produtos()->impressao(), 'Mudar o preco do cadastro tem de mudar a impressao.');
    }

    public function test_cada_mudanca_no_carne_muda_a_impressao(): void
    {
        $original = $this->produtos(pagamento: $this->carne());
        $parcelas = $this->carne()->parcelasPersonalizadas;

        $outroValor = $parcelas;
        $outroValor[0]['valor'] = 100.0;
        $outroVencimento = $parcelas;
        $outroVencimento[1]['data_vencimento'] = Carbon::parse('2027-02-20');
        $outraCompetencia = $parcelas;
        $outraCompetencia[1]['mes_referencia'] = Carbon::parse('2027-03-01');

        $this->assertNotSame($original->impressao(), $this->produtos(pagamento: $this->carne(3))->impressao());
        $this->assertNotSame($original->impressao(), $this->produtos(pagamento: $this->carne(primeiro: '2027-01-15'))->impressao());
        $this->assertNotSame($original->impressao(), $this->produtos(pagamento: $this->carne(parcelas: $outroValor))->impressao());
        $this->assertNotSame($original->impressao(), $this->produtos(pagamento: $this->carne(parcelas: $outroVencimento))->impressao());
        // Competencia nao muda o que o cliente paga nem quando.
        $this->assertSame($original->impressao(), $this->produtos(pagamento: $this->carne(parcelas: $outraCompetencia))->impressao());
    }

    /** Por onde o carne sera cobrado faz parte do combinado. */
    public function test_mudar_o_canal_do_carne_muda_a_impressao(): void
    {
        $com = $this->carne();
        $sem = new PagamentoDaVenda($com->condicao, $com->recebimentos, $com->numeroParcelas, $com->primeiroVencimento, $com->parcelasPersonalizadas);

        $this->assertNotSame($this->produtos(pagamento: $com)->impressao(), $this->produtos(pagamento: $sem)->impressao());
    }

    public function test_servico_unico_muda_com_profissional_horario_e_valor_mas_nao_com_a_observacao(): void
    {
        $servico = $this->servico(TipoServico::Unico);
        $outro = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa']);
        $foto = fn (array $mudou = [], float $cobrado = 90): string => FotoDaVenda::deServicoUnico(
            $this->ctx['empresa']->id,
            new AgendamentoData(...$mudou + [
                'cliente_id' => $this->cliente->id, 'servico_id' => $servico->id,
                'atendente_id' => $this->ctx['usuario']->id, 'inicio' => Carbon::parse('2026-12-28 10:00'),
            ]),
            CalculoDoDesconto::deServicoUnico($servico, $cobrado),
            $this->aVista(),
        )->impressao();

        $this->assertSame($foto(), $foto(['observacoes' => 'Cliente alergica']));
        $this->assertNotSame($foto(), $foto(['atendente_id' => $outro->id]));
        $this->assertNotSame($foto(), $foto(['inicio' => Carbon::parse('2026-12-28 10:30')]));
        $this->assertNotSame($foto(), $foto(cobrado: 89));
        $this->assertNotSame($foto(), $foto(['servico_id' => $this->servico(TipoServico::Unico)->id]));
        $this->assertNotSame($foto(), $foto(['cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id]));
        $filial = $this->criarEmpresaExtra($this->ctx['rede']->id, 'Filial');
        $this->assertNotSame($foto(), FotoDaVenda::deServicoUnico(
            $filial->id,
            new AgendamentoData(cliente_id: $this->cliente->id, servico_id: $servico->id, atendente_id: $this->ctx['usuario']->id, inicio: Carbon::parse('2026-12-28 10:00')),
            CalculoDoDesconto::deServicoUnico($servico, 90),
            $this->aVista(),
        )->impressao());
    }

    /** Uma mudanca de cada vez no pacote: cliente, profissional, servico, unidade e cobrado. */
    public function test_etapas_muda_com_cliente_profissional_servico_unidade_e_valor(): void
    {
        $servico = $this->servico(TipoServico::Etapas, 2);
        $gemeo = $this->servico(TipoServico::Etapas, 2);
        $outroCliente = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id]);
        $outroProfissional = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa']);
        $filial = $this->criarEmpresaExtra($this->ctx['rede']->id, 'Filial');
        $foto = fn (?int $cliente = null, ?int $profissional = null, ?Servico $qual = null, ?int $unidade = null, float $cobrado = 90): string => FotoDaVenda::deEtapas(
            $unidade ?? $this->ctx['empresa']->id,
            new VenderEtapasData($cliente ?? $this->cliente->id, ($qual ?? $servico)->id, $profissional ?? $this->ctx['usuario']->id, $cobrado, '10:00', ['2026-12-28', '2027-01-04']),
            CalculoDoDesconto::deEtapas($qual ?? $servico, 2, $cobrado),
            $this->aVista(),
        )->impressao();

        $mudancas = [
            'cliente' => $foto(cliente: $outroCliente->id), 'profissional' => $foto(profissional: $outroProfissional->id),
            'servico' => $foto(qual: $gemeo), 'unidade' => $foto(unidade: $filial->id), 'cobrado' => $foto(cobrado: 89.99),
        ];

        foreach ($mudancas as $qual => $impressao) {
            $this->assertNotSame($foto(), $impressao, "Mudar {$qual} tem de mudar a impressao.");
        }
    }

    public function test_etapas_muda_com_a_quantidade_e_o_horario_de_uma_sessao(): void
    {
        $servico = $this->servico(TipoServico::Etapas, 5);
        $foto = fn (array $datas, ?array $horarios = null): string => FotoDaVenda::deEtapas(
            $this->ctx['empresa']->id,
            new VenderEtapasData($this->cliente->id, $servico->id, $this->ctx['usuario']->id, 90.0, '10:00', $datas, $horarios),
            CalculoDoDesconto::deEtapas($servico, count($datas), 90.0),
            $this->aVista(),
        )->impressao();

        $original = $foto(['2026-12-28', '2027-01-04']);

        $this->assertSame($original, $foto(['2026-12-28', '2027-01-04'], ['10:00', '10:00']));
        $this->assertNotSame($original, $foto(['2026-12-28', '2027-01-04'], ['10:00', '11:00']));
        $this->assertNotSame($original, $foto(['2026-12-28', '2027-01-05']));
        $this->assertNotSame($original, $foto(['2026-12-28', '2027-01-04', '2027-01-11']));
    }

    public function test_sabe_quando_so_a_tabela_do_cadastro_mudou(): void
    {
        $guardada = json_decode((string) json_encode($this->produtos()->dados()), true);
        $this->assertFalse($this->produtos()->soMudouATabela($guardada), 'Nada mudou.');

        $this->shampoo->update(['valor_venda' => 50]);
        $this->assertTrue($this->produtos()->soMudouATabela($guardada));
        $this->assertFalse($this->produtos($this->itens(qtdShampoo: 3))->soMudouATabela($guardada));
    }

    private function servico(TipoServico $tipo, ?int $etapas = null): Servico
    {
        return ServicoFactory::new()->create([
            'rede_id' => $this->ctx['rede']->id, 'tipo' => $tipo, 'valor' => 100, 'qtd_etapas' => $etapas, 'duracao' => 30,
        ]);
    }
}
