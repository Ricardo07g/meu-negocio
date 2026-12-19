<?php

declare(strict_types=1);

namespace Tests\Feature\Busca;

use App\Enums\{StatusVendaEtapas, StatusVendaProduto};
use App\Modules\Agenda\Models\Agendamento;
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

    // ── Isolamento entre redes ──────────────────────────────────────────────
    // O grupo `or` da busca (nome OU id) tem de ficar dentro de um `where(fn)`: sem ele, o `or`
    // escapa do escopo de rede. Cada teste cria na rede B um registro com o MESMO nome e confere
    // que o Admin da rede A nao o ve, nem pelo nome nem pelo id.

    private function redeB(): array
    {
        return ['rede_id' => ($b = $this->criarRede('b'))['rede']->id, 'empresa_id' => $b['empresa']->id]
            + ['usuario_id' => $b['usuario']->id];
    }

    public function test_despesas_busca_nao_traz_titulo_de_outra_rede(): void
    {
        $b = $this->redeB();
        $minha = DespesaFactory::new()->create($this->base() + ['nome' => 'Aluguel compartilhado']);
        $deB = DespesaFactory::new()->create(['rede_id' => $b['rede_id'], 'empresa_id' => $b['empresa_id'], 'nome' => 'Aluguel compartilhado']);

        $porNome = $this->get(route('despesas.index', ['q' => 'aluguel']))->assertOk()->viewData('despesas')->pluck('id');
        $this->assertTrue($porNome->contains($minha->id));
        $this->assertFalse($porNome->contains($deB->id));

        $porId = $this->get(route('despesas.index', ['q' => (string) $deB->id]))->assertOk()->viewData('despesas')->pluck('id');
        $this->assertFalse($porId->contains($deB->id));
    }

    public function test_pagamentos_busca_nao_traz_titulo_de_outra_rede(): void
    {
        $b = $this->redeB();
        $minha = ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'nome' => 'Ana Souza']);
        $daB = ClienteFactory::new()->create(['rede_id' => $b['rede_id'], 'nome' => 'Ana Souza']);
        $meu = PagamentoFactory::new()->aPrazo()->create($this->base() + ['cliente_id' => $minha->id]);
        $deB = PagamentoFactory::new()->aPrazo()->create(['rede_id' => $b['rede_id'], 'empresa_id' => $b['empresa_id'], 'cliente_id' => $daB->id]);

        $porNome = $this->get(route('pagamentos.index', ['q' => 'ana']))->assertOk()->viewData('pagamentos')->pluck('id');
        $this->assertTrue($porNome->contains($meu->id));
        $this->assertFalse($porNome->contains($deB->id));

        $porId = $this->get(route('pagamentos.index', ['q' => (string) $deB->id]))->assertOk()->viewData('pagamentos')->pluck('id');
        $this->assertFalse($porId->contains($deB->id));
    }

    public function test_vendas_de_produto_busca_nao_traz_venda_de_outra_rede(): void
    {
        $b = $this->redeB();
        $criar = function (int $redeId, int $empresaId, int $usuarioId): VendaProduto {
            $cliente = ClienteFactory::new()->create(['rede_id' => $redeId, 'nome' => 'Carla Mendes']);

            return VendaProduto::create([
                'rede_id' => $redeId, 'empresa_id' => $empresaId, 'cliente_id' => $cliente->id, 'usuario_id' => $usuarioId,
                'data' => now()->format('Y-m-d'), 'subtotal' => 50, 'desconto' => 0, 'acrescimo' => 0,
                'valor_total' => 50, 'status' => StatusVendaProduto::Ativa,
            ]);
        };
        $minha = $criar($this->ctx['rede']->id, $this->ctx['empresa']->id, $this->ctx['usuario']->id);
        $deB = $criar($b['rede_id'], $b['empresa_id'], $b['usuario_id']);

        $this->assertSame([['tipo' => 'produto', 'id' => $minha->id]], $this->vendasEncontradas(['tipo' => 'produto', 'q' => 'carla']));
        $this->assertNotContains(
            ['tipo' => 'produto', 'id' => $deB->id],
            $this->vendasEncontradas(['tipo' => 'produto', 'q' => (string) $deB->id]),
        );
    }

    public function test_vendas_em_etapas_busca_nao_traz_venda_de_outra_rede(): void
    {
        $b = $this->redeB();
        $criar = function (int $redeId, int $empresaId, int $usuarioId): VendaEtapas {
            $cliente = ClienteFactory::new()->create(['rede_id' => $redeId, 'nome' => 'Dora Alves']);
            $servico = ServicoFactory::new()->create(['rede_id' => $redeId, 'nome' => 'Pacote drenagem']);

            return VendaEtapas::create([
                'rede_id' => $redeId, 'empresa_id' => $empresaId, 'cliente_id' => $cliente->id, 'servico_id' => $servico->id,
                'atendente_id' => $usuarioId, 'data' => now()->format('Y-m-d'), 'valor_total' => 300, 'desconto' => 0,
                'acrescimo' => 0, 'qtd_etapas' => 3, 'status' => StatusVendaEtapas::Ativo,
            ]);
        };
        $minha = $criar($this->ctx['rede']->id, $this->ctx['empresa']->id, $this->ctx['usuario']->id);
        $deB = $criar($b['rede_id'], $b['empresa_id'], $b['usuario_id']);

        $this->assertSame([['tipo' => 'etapas', 'id' => $minha->id]], $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'drenagem']));
        $this->assertNotContains(
            ['tipo' => 'etapas', 'id' => $deB->id],
            $this->vendasEncontradas(['tipo' => 'servico', 'q' => (string) $deB->id]),
        );
    }

    public function test_vendas_de_servico_unico_busca_nao_traz_venda_de_outra_rede(): void
    {
        $b = $this->redeB();
        $criar = function (int $redeId, int $empresaId, int $usuarioId): Agendamento {
            $cliente = ClienteFactory::new()->create(['rede_id' => $redeId, 'nome' => 'Eva Rocha']);
            $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $redeId, 'nome' => 'Massagem relaxante']);
            $ag = AgendamentoFactory::new()->confirmado()->create([
                'rede_id' => $redeId, 'empresa_id' => $empresaId, 'cliente_id' => $cliente->id,
                'servico_id' => $servico->id, 'atendente_id' => $usuarioId,
            ]);
            PagamentoFactory::new()->aPrazo()->create([
                'rede_id' => $redeId, 'empresa_id' => $empresaId, 'cliente_id' => $cliente->id, 'agendamento_id' => $ag->id,
            ]);

            return $ag;
        };
        $minha = $criar($this->ctx['rede']->id, $this->ctx['empresa']->id, $this->ctx['usuario']->id);
        $deB = $criar($b['rede_id'], $b['empresa_id'], $b['usuario_id']);

        $this->assertSame([['tipo' => 'unico', 'id' => $minha->id]], $this->vendasEncontradas(['tipo' => 'servico', 'q' => 'massagem']));
        $this->assertNotContains(
            ['tipo' => 'unico', 'id' => $deB->id],
            $this->vendasEncontradas(['tipo' => 'servico', 'q' => (string) $deB->id]),
        );
    }
}
