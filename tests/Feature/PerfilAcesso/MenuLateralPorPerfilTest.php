<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\AprovacaoDeDescontoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O menu lateral mostra a cada pessoa so o que o perfil dela abre — e nenhum titulo de secao
 * sem item embaixo (o "Financeiro" solto para quem nao tem nada do financeiro).
 */
class MenuLateralPorPerfilTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissoes
     */
    private function funcionario(array $permissoes, string $planoSlug = Plano::PRO): Usuario
    {
        $contexto = $this->criarRede(planoSlug: $planoSlug);
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Funcionario');
        $usuario->givePermissionTo($permissoes);

        return $usuario;
    }

    /**
     * So o `<nav>` do menu: a pagina tambem tem links (a barra do celular, os cartoes do painel) que
     * nao dizem nada sobre o menu.
     */
    private function menuDe(Usuario $usuario, string $rota = 'dashboard'): TestResponse
    {
        $pagina = (string) $this->actingAs($usuario)->get(route($rota))->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<nav class="mn-menu"[^>]*>.*?</nav>#s', $pagina, $menu));

        return TestResponse::fromBaseResponse(response($menu[0]));
    }

    public function test_titulo_de_secao_so_aparece_quando_ha_item_visivel(): void
    {
        $recepcao = $this->funcionario(['cliente.ver', 'agendamento.ver', 'servico.ver']);

        $this->menuDe($recepcao)
            ->assertSee('data-menu-secao="dia-a-dia"', false)
            ->assertSee('data-menu-secao="clientes"', false)
            ->assertDontSee('data-menu-secao="financeiro"', false)
            ->assertDontSee('data-menu-secao="estoque"', false)
            ->assertDontSee('data-menu-secao="ajustes"', false)
            ->assertSee(route('agenda.index'), false)
            ->assertSee(route('clientes.index'), false)
            ->assertDontSee(route('caixas.index'), false)
            ->assertDontSee(route('pagamentos.index'), false);
    }

    public function test_perfil_financeiro_ve_so_o_caixa_no_dia_a_dia(): void
    {
        $financeiro = $this->funcionario(['financeiro.ver', 'pagamento.ver', 'despesa.ver']);

        // O Caixa mora no "Dia a dia"; Agenda e Vendas continuam de fora para esse perfil.
        $this->menuDe($financeiro)
            ->assertSee('data-menu-secao="dia-a-dia"', false)
            ->assertDontSee(route('agenda.index'), false)
            ->assertDontSee(route('vendas.index'), false)
            ->assertDontSee('data-menu-secao="clientes"', false)
            ->assertSee('data-menu-secao="financeiro"', false)
            ->assertSee(route('pagamentos.index'), false)
            ->assertSee(route('despesas.index'), false)
            ->assertSee(route('caixas.index'), false)
            ->assertSee(route('caixas.recebimentos'), false)
            ->assertDontSee(route('contas.index'), false)
            ->assertDontSee(route('formas-pagamento.index'), false);
    }

    public function test_sem_nenhuma_permissao_sobra_so_o_inicio(): void
    {
        $semPermissao = $this->funcionario([]);

        $this->menuDe($semPermissao)
            ->assertSee('Início')
            ->assertDontSee('mn-menu-grupo', false);
    }

    public function test_admin_ve_todas_as_secoes(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->menuDe($contexto['usuario'])
            ->assertSeeInOrder([
                'data-menu-secao="dia-a-dia"',
                'data-menu-secao="clientes"',
                'data-menu-secao="financeiro"',
                'data-menu-secao="estoque"',
                'data-menu-secao="ajustes"',
            ], false)
            ->assertSee(route('categorias-produto.index'), false)
            ->assertSee(route('categorias-despesa.index'), false)
            ->assertSee(route('assinatura.index'), false);
    }

    public function test_licenca_sem_financeiro_esconde_a_secao_inteira_inclusive_categorias_de_despesa(): void
    {
        // As rotas de categoria de despesa estao atras do `verificar.plano:financeiro`: o item nao
        // pode aparecer numa unidade que nao tem o modulo.
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);

        $this->menuDe($contexto['usuario'])
            ->assertDontSee('data-menu-secao="financeiro"', false)
            ->assertDontSee('data-menu-secao="estoque"', false)
            ->assertDontSee(route('categorias-despesa.index'), false)
            ->assertDontSee(route('movimentos-estoque.index'), false)
            ->assertSee(route('categorias-produto.index'), false);
    }

    public function test_item_continua_marcado_nas_telas_internas(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $menu = (string) $this->menuDe($contexto['usuario'], 'clientes.create')->getContent();

        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('clientes.index'), '/').'" class="mn-menu-item[^"]*"\s+aria-current="page"\s*>/',
            $menu,
        );
        $this->assertSame(1, substr_count($menu, 'aria-current="page"'));
    }

    public function test_botao_de_expandir_o_menu_recolhido_usa_o_id_que_o_tema_procura(): void
    {
        // O tema mostra `#menu-expend-button` ao recolher; com outro id, quem recolhia o menu ficava
        // sem botao para abri-lo de novo.
        $contexto = $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('id="menu-expend-button"', false)
            ->assertDontSee('javascript:void(0);" id="menu-mini-button"', false);
    }

    // ── Aprovacoes de desconto (ADR-0040) ─────────────────────────────────

    public function test_aprovacoes_de_desconto_so_para_quem_aprova(): void
    {
        $rota = route('aprovacoes-desconto.index');
        $vende = $this->funcionario(['agendamento.ver', 'agendamento.criar']);
        $aprova = $this->funcionario(['desconto.aprovar']);
        $aprovaNoGratis = $this->funcionario(['desconto.aprovar'], Plano::GRATIS);
        $admin = $this->criarRede()['usuario'];

        $this->menuDe($vende)->assertDontSee($rota, false);
        $this->menuDe($aprova)->assertSee('data-menu-secao="dia-a-dia"', false)->assertSee($rota, false);
        $this->menuDe($aprovaNoGratis)->assertSee($rota, false);
        $this->menuDe($admin)->assertSee($rota, false);
    }

    public function test_menu_conta_so_os_pedidos_que_a_pessoa_pode_decidir(): void
    {
        $loja = $this->criarRede();
        $perfil = $this->garantirRole('Gerente', $loja['rede']);
        $perfil->syncPermissions(['desconto.aprovar']);
        $perfil->forceFill(['limite_desconto' => 10])->save();
        $gerente = $this->criarUsuarioComum($loja['rede'], $loja['empresa'], 'Gerente');

        foreach ([[100, 95], [100, 91], [100, 50]] as [$tabela, $cobrado]) {
            AprovacaoDeDescontoFactory::new()->valores($tabela, $cobrado)
                ->create(['solicitante_id' => $this->criarUsuarioComum($loja['rede'], $loja['empresa'], 'Vendedor')->id]);
        }

        $this->menuDe($gerente)->assertSee('2<span class="visually-hidden"> descontos esperando', false);
        $this->menuDe($loja['usuario'])->assertSee('3<span class="visually-hidden"> descontos esperando', false);
    }
}
