<?php

declare(strict_types=1);

namespace Tests\Feature\Produto;

use App\Modules\Tenant\Models\Rede;
use Database\Factories\ProdutoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Busca AJAX de produtos (GET produtos/buscar): alimenta o cadastro e o carrinho da tela de
 * venda. Abre para `produto.ver` ou `agendamento.criar` (quem vende); os demais recebem 403.
 */
class BuscaProdutoPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    /** @param array{rede: Rede} $contexto */
    private function criarProduto(array $contexto): void
    {
        ProdutoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'nome' => 'Shampoo Premium',
            'ativo' => true,
        ]);
    }

    public function test_quem_ve_produtos_busca_produtos(): void
    {
        $contexto = $this->criarRede();
        $this->criarProduto($contexto);
        $this->entrarComPermissoes($contexto, ['produto.ver']);

        $this->getJson(route('produtos.buscar', ['q' => 'Shampoo']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Shampoo Premium');
    }

    public function test_quem_vende_busca_produtos_para_o_carrinho(): void
    {
        $contexto = $this->criarRede();
        $this->criarProduto($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('produtos.buscar', ['q' => 'Shampoo']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Shampoo Premium');
    }

    public function test_busca_de_produtos_e_negada_sem_nenhuma_das_permissoes(): void
    {
        $contexto = $this->criarRede();
        $this->criarProduto($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'agendamento.ver', 'servico.ver']);

        $this->getJson(route('produtos.buscar', ['q' => 'Shampoo']))->assertForbidden();
    }

    public function test_busca_de_produtos_nao_alcanca_produto_de_outra_rede(): void
    {
        $contexto = $this->criarRede();
        $this->criarProduto($this->criarRede());
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('produtos.buscar', ['q' => 'Shampoo']))
            ->assertOk()
            ->assertExactJson([]);
    }
}
