<?php

declare(strict_types=1);

namespace Tests\Feature\Produto;

use Database\Factories\ProdutoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Preco de custo e margem sao dado financeiro: a tela do produto so os mostra a quem edita o
 * produto (que ja ve o custo no formulario). Quem so consulta ou vende ve o preco de venda.
 */
class CustoDoProdutoPorPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    public function test_so_com_produto_ver_a_tela_nao_mostra_custo_nem_margem(): void
    {
        $contexto = $this->criarRede();
        $produto = ProdutoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'valor_venda' => 80.00,
            'valor_custo' => 30.00,
        ]);
        $this->entrarComPermissoes($contexto, ['produto.ver']);

        $this->get(route('produtos.show', $produto))
            ->assertOk()
            ->assertSee('R$ 80,00')
            ->assertDontSee('Preço de Custo')
            ->assertDontSee('R$ 30,00')
            ->assertDontSee('166,7%');
    }

    public function test_quem_edita_o_produto_ve_custo_e_margem(): void
    {
        $contexto = $this->criarRede();
        $produto = ProdutoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'valor_venda' => 80.00,
            'valor_custo' => 30.00,
        ]);
        $this->entrarComPermissoes($contexto, ['produto.ver', 'produto.editar']);

        $this->get(route('produtos.show', $produto))
            ->assertOk()
            ->assertSee('Preço de Custo')
            ->assertSee('R$ 30,00')
            ->assertSee('166,7%');
    }
}
