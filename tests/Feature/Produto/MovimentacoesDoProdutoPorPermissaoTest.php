<?php

declare(strict_types=1);

namespace Tests\Feature\Produto;

use App\Modules\Produto\Models\Produto;
use App\Modules\Tenant\Models\{Empresa, Plano, Rede};
use Database\Factories\{MovimentoEstoqueFactory, ProdutoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * A tela do produto (produtos/{produto}) so lista as movimentacoes de estoque a quem tem
 * `movimento_estoque.ver` e com o estoque no plano da empresa — a mesma regra da tela de
 * movimentacoes. Com so `produto.ver` mostra o cadastro.
 */
class MovimentacoesDoProdutoPorPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const CARD_MOVIMENTOS = '<h5 class="card-title">Movimentações de Estoque</h5>';

    /** @param array{rede: Rede, empresa: Empresa} $contexto */
    private function criarProdutoComMovimento(array $contexto): Produto
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'nome' => 'Creme Hidratante']);

        MovimentoEstoqueFactory::new()->saida()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'produto_id' => $produto->id,
            'quantidade' => 7,
        ]);

        return $produto;
    }

    public function test_so_com_produto_ver_a_tela_nao_lista_movimentacoes(): void
    {
        $contexto = $this->criarRede();
        $produto = $this->criarProdutoComMovimento($contexto);
        $this->entrarComPermissoes($contexto, ['produto.ver']);

        $this->get(route('produtos.show', $produto))
            ->assertOk()
            ->assertSee('Creme Hidratante')
            ->assertDontSee(self::CARD_MOVIMENTOS, false)
            ->assertDontSee('Saída');
    }

    public function test_com_movimento_estoque_ver_e_plano_com_estoque_lista_movimentacoes(): void
    {
        $contexto = $this->criarRede();
        $produto = $this->criarProdutoComMovimento($contexto);
        $this->entrarComPermissoes($contexto, ['produto.ver', 'movimento_estoque.ver']);

        $this->get(route('produtos.show', $produto))
            ->assertOk()
            ->assertSee(self::CARD_MOVIMENTOS, false)
            ->assertSee('Saída');
    }

    public function test_com_movimento_estoque_ver_mas_plano_sem_estoque_nao_lista_movimentacoes(): void
    {
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $produto = $this->criarProdutoComMovimento($contexto);
        $this->entrarComPermissoes($contexto, ['produto.ver', 'movimento_estoque.ver']);

        $this->get(route('produtos.show', $produto))
            ->assertOk()
            ->assertDontSee(self::CARD_MOVIMENTOS, false);
    }
}
