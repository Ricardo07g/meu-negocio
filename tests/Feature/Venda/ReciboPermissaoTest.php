<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{StatusVendaEtapas, StatusVendaProduto};
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * O recibo (PDF) dos tres tipos de venda segue a mesma Policy da tela de detalhes: `view` da
 * venda (servico unico = Agendamento; etapas = VendaEtapas; produtos = VendaProduto), que pede
 * `agendamento.ver` e acesso a empresa da venda.
 */
class ReciboPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarVendaUnica(array $contexto, ?Empresa $empresa = null): Agendamento
    {
        $empresa ??= $contexto['empresa'];
        $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $contexto['rede']->id, 'valor' => 120.00]);

        $agendamento = AgendamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $empresa->id,
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
        ]);

        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $empresa->id,
            'cliente_id' => $cliente->id,
            'agendamento_id' => $agendamento->id,
            'valor_total' => 120.00,
        ]);
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $empresa->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 120.00,
        ]);

        return $agendamento;
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarVendaEtapas(array $contexto): VendaEtapas
    {
        $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $contexto['rede']->id, 'valor' => 100.00]);

        return VendaEtapas::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
            'data' => now()->format('Y-m-d'),
            'valor_total' => 200.00,
            'qtd_etapas' => 2,
            'status' => StatusVendaEtapas::Ativo,
        ]);
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarVendaProduto(array $contexto): VendaProduto
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'valor_venda' => 50.00]);

        $venda = VendaProduto::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'data' => now()->format('Y-m-d'),
            'subtotal' => 50.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'valor_total' => 50.00,
            'status' => StatusVendaProduto::Ativa,
        ]);
        $venda->itens()->create([
            'produto_id' => $produto->id,
            'descricao' => $produto->nome,
            'quantidade' => 1,
            'valor_unitario' => 50.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'subtotal' => 50.00,
        ]);

        return $venda;
    }

    public function test_recibo_de_servico_unico_abre_com_agendamento_ver(): void
    {
        $contexto = $this->criarRede();
        $agendamento = $this->criarVendaUnica($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.ver']);

        $this->get(route('vendas.recibo', ['tipo' => 'unico', 'id' => $agendamento->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_recibo_de_servico_unico_e_negado_sem_agendamento_ver(): void
    {
        $contexto = $this->criarRede();
        $agendamento = $this->criarVendaUnica($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'servico.ver', 'produto.ver']);

        $this->get(route('vendas.recibo', ['tipo' => 'unico', 'id' => $agendamento->id]))
            ->assertForbidden();
    }

    public function test_recibo_de_venda_de_produtos_abre_com_agendamento_ver(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVendaProduto($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.ver']);

        $this->get(route('vendas.recibo', ['tipo' => 'produto', 'id' => $venda->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_recibo_de_venda_de_produtos_e_negado_sem_agendamento_ver(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVendaProduto($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'servico.ver', 'produto.ver']);

        $this->get(route('vendas.recibo', ['tipo' => 'produto', 'id' => $venda->id]))
            ->assertForbidden();
    }

    public function test_recibo_de_venda_em_etapas_e_negado_sem_agendamento_ver(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVendaEtapas($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'servico.ver', 'produto.ver']);

        $this->get(route('vendas.recibo', ['tipo' => 'etapas', 'id' => $venda->id]))
            ->assertForbidden();
    }

    public function test_recibo_de_servico_unico_de_outra_empresa_da_rede_nao_e_alcancado(): void
    {
        $contexto = $this->criarRede();
        $outraEmpresa = $this->criarEmpresaExtra($contexto['rede']->id, 'Unidade B');
        $agendamento = $this->criarVendaUnica($contexto, $outraEmpresa);
        $this->entrarComPermissoes($contexto, ['agendamento.ver']);

        // O escopo de empresa nao acha a venda (findOrFail); o tratarErro do controller devolve
        // a pessoa com a mensagem de erro, sem PDF.
        $this->get(route('vendas.recibo', ['tipo' => 'unico', 'id' => $agendamento->id]))
            ->assertRedirect()
            ->assertSessionHas('erro');
    }
}
