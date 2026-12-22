<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use Database\Factories\{CategoriaDespesaFactory, CategoriaProdutoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Menu de acoes da linha (<x-acoes-linha>) nunca abre vazio.
 *
 * Nas listagens em que toda acao depende de permissao (categorias, usuarios, formas de
 * pagamento, unidades), quem so consulta nao ve o botao "mais acoes" nem a coluna "Ações".
 * Com uma acao so, o menu mostra so ela (sem divisor solto antes do Excluir).
 */
class MenuDeAcoesSemItemVazioTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const COLUNA = '<th class="text-end">Ações</th>';

    private const BOTAO = 'aria-label="Ações"';

    public function test_quem_so_ve_categorias_de_produto_nao_ve_coluna_nem_menu(): void
    {
        $contexto = $this->criarRede();
        CategoriaProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id, 'descricao' => 'Cabelo']);
        $this->entrarComPermissoes($contexto, ['produto.ver']);

        $this->get(route('categorias-produto.index'))->assertOk()
            ->assertSee('Cabelo')
            ->assertDontSee(self::COLUNA, false)
            ->assertDontSee(self::BOTAO, false);
    }

    public function test_quem_edita_categorias_de_produto_ve_o_menu(): void
    {
        $contexto = $this->criarRede();
        $categoria = CategoriaProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $this->entrarComPermissoes($contexto, ['produto.ver', 'produto.editar']);

        $this->get(route('categorias-produto.index'))->assertOk()
            ->assertSee(self::COLUNA, false)
            ->assertSee(self::BOTAO, false)
            ->assertSee(route('categorias-produto.edit', $categoria), false)
            ->assertDontSee('action="'.route('categorias-produto.destroy', $categoria).'"', false);
    }

    public function test_so_excluir_mostra_o_excluir_sem_divisor_solto(): void
    {
        $contexto = $this->criarRede();
        CategoriaProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $this->entrarComPermissoes($contexto, ['produto.ver', 'produto.excluir']);

        $html = (string) $this->get(route('categorias-produto.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Excluir', $html);
        $this->assertDoesNotMatchRegularExpression('/<ul class="dropdown-menu[^"]*">\s*<li class="dropdown-divider">/', $html);
    }

    public function test_quem_so_ve_categorias_de_despesa_nao_ve_coluna_nem_menu(): void
    {
        $contexto = $this->criarRede();
        CategoriaDespesaFactory::new()->create(['rede_id' => $contexto['rede']->id, 'descricao' => 'Aluguel']);
        $this->entrarComPermissoes($contexto, ['categoria_despesa.ver']);

        $this->get(route('categorias-despesa.index'))->assertOk()
            ->assertSee('Aluguel')
            ->assertDontSee(self::COLUNA, false)
            ->assertDontSee(self::BOTAO, false);
    }

    public function test_quem_so_ve_usuarios_nao_ve_coluna_nem_menu(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['usuario.ver']);

        $this->get(route('usuarios.index'))->assertOk()
            ->assertSee($contexto['usuario']->nome)
            ->assertDontSee(self::COLUNA, false)
            ->assertDontSee(self::BOTAO, false);
    }

    public function test_quem_so_ve_formas_de_pagamento_nao_ve_coluna_nem_menu(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['forma_pagamento.ver']);

        $this->get(route('formas-pagamento.index'))->assertOk()
            ->assertSee('Dinheiro')
            ->assertDontSee(self::COLUNA, false)
            ->assertDontSee(self::BOTAO, false);
    }

    public function test_quem_so_ve_as_unidades_nao_ve_coluna_nem_menu(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['empresa.ver']);

        $this->get(route('empresas.index'))->assertOk()
            ->assertSee($contexto['empresa']->nome)
            ->assertDontSee(self::COLUNA, false)
            ->assertDontSee(self::BOTAO, false);
    }

    public function test_admin_continua_vendo_os_menus(): void
    {
        $contexto = $this->criarRedeAutenticada();
        CategoriaProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id]);

        foreach (['categorias-produto.index', 'usuarios.index', 'formas-pagamento.index', 'empresas.index'] as $rota) {
            $this->get(route($rota))->assertOk()
                ->assertSee(self::COLUNA, false)
                ->assertSee(self::BOTAO, false);
        }
    }
}
