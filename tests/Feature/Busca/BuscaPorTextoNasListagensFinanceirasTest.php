<?php

declare(strict_types=1);

namespace Tests\Feature\Busca;

use App\Enums\{StatusVendaEtapas, StatusVendaProduto};
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use Database\Factories\{AgendamentoFactory, ClienteFactory, DespesaFactory, PagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * `q=` nas listagens de Despesa, Pagamento e Venda: o texto busca por nome e o numero busca
 * tambem por id. Comparar a coluna bigint `id` com texto ("ana") da erro no Postgres
 * (`invalid input syntax for type bigint`) e a tela caia no tratamento de erro — por isso
 * o `id` so entra na busca quando o termo e so digitos.
 */
class BuscaPorTextoNasListagensFinanceirasTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->criarRedeAutenticada();
    }

    private function base(): array
    {
        return ['rede_id' => $this->ctx['rede']->id, 'empresa_id' => $this->ctx['empresa']->id];
    }

    public function test_despesas_busca_por_texto_e_por_id(): void
    {
        $alvo = DespesaFactory::new()->create($this->base() + ['nome' => 'Aluguel da sala']);
        $outra = DespesaFactory::new()->create($this->base() + ['nome' => 'Material de limpeza']);

        $resp = $this->get(route('despesas.index', ['q' => 'ALUGUEL']))->assertOk();
        $ids = $resp->viewData('despesas')->pluck('id');
        $this->assertTrue($ids->contains($alvo->id));
        $this->assertFalse($ids->contains($outra->id));

        $resp = $this->get(route('despesas.index', ['q' => (string) $outra->id]))->assertOk();
        $this->assertTrue($resp->viewData('despesas')->pluck('id')->contains($outra->id));
    }

    public function test_despesas_busca_por_numero_longo_como_a_linha_do_boleto(): void
    {
        $linha = '34191790010104351004791020150008291070026000';
        $linha .= '123';
        $this->assertSame(47, strlen($linha));
        $alvo = DespesaFactory::new()->create($this->base() + ['documento' => $linha]);
        $outra = DespesaFactory::new()->create($this->base() + ['documento' => '999']);

        $resp = $this->get(route('despesas.index', ['q' => $linha]))->assertOk();

        $ids = $resp->viewData('despesas')->pluck('id');
        $this->assertTrue($ids->contains($alvo->id));
        $this->assertFalse($ids->contains($outra->id));
    }

    public function test_pagamentos_busca_por_cliente_e_por_id(): void
    {
        $ana = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Ana Souza']);
        $bia = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Bia Lima']);
        $daAna = PagamentoFactory::new()->aPrazo()->create($this->base() + ['cliente_id' => $ana->id]);
        $daBia = PagamentoFactory::new()->aPrazo()->create($this->base() + ['cliente_id' => $bia->id]);

        $resp = $this->get(route('pagamentos.index', ['q' => 'ana']))->assertOk();
        $ids = $resp->viewData('pagamentos')->pluck('id');
        $this->assertTrue($ids->contains($daAna->id));
        $this->assertFalse($ids->contains($daBia->id));

        $resp = $this->get(route('pagamentos.index', ['q' => (string) $daBia->id]))->assertOk();
        $this->assertTrue($resp->viewData('pagamentos')->pluck('id')->contains($daBia->id));
    }

    /** @return array<int, array{tipo: string, id: int}> */
    private function vendasEncontradas(array $filtros): array
    {
        $resp = $this->get(route('vendas.index', $filtros))->assertOk();

        return collect($resp->viewData('vendas')->items())
            ->map(fn ($v) => ['tipo' => data_get($v, 'tipo'), 'id' => data_get($v, 'id')])
            ->all();
    }

    public function test_vendas_de_produto_busca_por_cliente_e_por_id(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Carla Mendes']);
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'valor_venda' => 50]);
        $venda = VendaProduto::create($this->base() + [
            'cliente_id' => $cliente->id, 'usuario_id' => $this->ctx['usuario']->id,
            'data' => now()->format('Y-m-d'), 'subtotal' => 50, 'desconto' => 0, 'acrescimo' => 0,
            'valor_total' => 50, 'status' => StatusVendaProduto::Ativa,
        ]);
        $venda->itens()->create([
            'produto_id' => $produto->id, 'descricao' => 'Shampoo hidratante', 'quantidade' => 1,
            'valor_unitario' => 50, 'desconto' => 0, 'acrescimo' => 0, 'subtotal' => 50,
        ]);
        $esperado = [['tipo' => 'produto', 'id' => $venda->id]];

        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'produto', 'q' => 'carla']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'produto', 'q' => 'SHAMPOO']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'produto', 'q' => (string) $venda->id]));
        $this->assertSame([], $this->vendasEncontradas(['tipo' => 'produto', 'q' => 'inexistente']));
    }

    public function test_vendas_em_etapas_busca_por_cliente_servico_e_id(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Dora Alves']);
        $servico = ServicoFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Pacote drenagem']);
        $venda = VendaEtapas::create($this->base() + [
            'cliente_id' => $cliente->id, 'servico_id' => $servico->id, 'atendente_id' => $this->ctx['usuario']->id,
            'data' => now()->format('Y-m-d'), 'valor_total' => 300, 'desconto' => 0, 'acrescimo' => 0,
            'qtd_etapas' => 3, 'status' => StatusVendaEtapas::Ativo,
        ]);
        $esperado = [['tipo' => 'etapas', 'id' => $venda->id]];

        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'dora']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'DRENAGEM']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => (string) $venda->id]));
    }

    public function test_vendas_de_servico_unico_busca_por_cliente_servico_e_id(): void
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Eva Rocha']);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Massagem relaxante']);
        $agendamento = AgendamentoFactory::new()->confirmado()->create($this->base() + [
            'cliente_id' => $cliente->id, 'servico_id' => $servico->id, 'atendente_id' => $this->ctx['usuario']->id,
        ]);
        PagamentoFactory::new()->aPrazo()->create($this->base() + [
            'cliente_id' => $cliente->id, 'agendamento_id' => $agendamento->id,
        ]);
        $esperado = [['tipo' => 'unico', 'id' => $agendamento->id]];

        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'eva']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'MASSAGEM']));
        $this->assertSame($esperado, $this->vendasEncontradas(['tipo' => 'servico', 'q' => (string) $agendamento->id]));
    }
}
