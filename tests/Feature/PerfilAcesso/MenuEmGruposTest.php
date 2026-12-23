<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Menu\{ItemDoMenu, MenuLateral, SecaoDoMenu};
use App\Support\PlanoVigente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O menu em grupos de uso (visual novo, etapa 2): "Dia a dia", "Clientes e catalogo", "Financeiro",
 * "Estoque" e o "Ajustes" recolhido no fim. Muda a arrumacao; quem ve o que continua igual.
 */
class MenuEmGruposTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissoes
     */
    private function funcionario(array $permissoes, string $planoSlug = Plano::PRO): Usuario
    {
        // Cada pessoa e de uma rede nova: sem sair da anterior, o perfil da rede nova seria recusado.
        $this->app['auth']->forgetGuards();
        $contexto = $this->criarRede(planoSlug: $planoSlug);
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Funcionario');
        $usuario->givePermissionTo($permissoes);

        return $usuario;
    }

    private function admin(): Usuario
    {
        return $this->criarRedeAutenticada()['usuario'];
    }

    /** @return list<SecaoDoMenu> */
    private function secoes(Usuario $usuario): array
    {
        $this->actingAs($usuario);

        return MenuLateral::para($usuario, PlanoVigente::resolver());
    }

    private function secaoOuNull(string $chave, Usuario $usuario): ?SecaoDoMenu
    {
        foreach ($this->secoes($usuario) as $secao) {
            if ($secao->chave === $chave) {
                return $secao;
            }
        }

        return null;
    }

    private function secao(string $chave, Usuario $usuario): SecaoDoMenu
    {
        $secao = $this->secaoOuNull($chave, $usuario);
        $this->assertNotNull($secao, "a secao {$chave} deveria aparecer");

        return $secao;
    }

    /** @return list<string|null> */
    private function rotasDa(string $chave, Usuario $usuario): array
    {
        return array_map(fn (ItemDoMenu $item): ?string => $item->rota, $this->secao($chave, $usuario)->itens);
    }

    /** @return list<string|null> */
    private function rotasDaPagina(Usuario $usuario): array
    {
        $rotas = [];
        foreach ($this->secoes($usuario) as $secao) {
            foreach ($secao->itens as $item) {
                $rotas[] = $item->rota;
            }
        }

        return $rotas;
    }

    public function test_grupos_na_ordem_de_uso_para_o_admin(): void
    {
        $chaves = array_map(fn (SecaoDoMenu $s): string => $s->chave, $this->secoes($this->admin()));

        $this->assertSame(['inicio', 'dia-a-dia', 'clientes', 'financeiro', 'estoque', 'ajustes'], $chaves);
    }

    public function test_caixa_fica_no_dia_a_dia_e_continua_exigindo_financeiro(): void
    {
        $pro = $this->funcionario(['financeiro.ver']);
        $this->assertContains('caixas.index', $this->rotasDa('dia-a-dia', $pro));
        $this->assertNotContains('caixas.index', $this->rotasDa('financeiro', $pro));

        $gratis = $this->funcionario(['financeiro.ver'], Plano::GRATIS);
        $this->assertNotContains('caixas.index', $this->rotasDaPagina($gratis));
    }

    public function test_dia_a_dia_tem_agenda_vendas_aprovacoes_e_caixa_nessa_ordem(): void
    {
        $this->assertSame(
            ['agenda.index', 'vendas.index', 'aprovacoes-desconto.index', 'caixas.index'],
            $this->rotasDa('dia-a-dia', $this->admin()),
        );
    }

    public function test_ajustes_reune_equipe_e_negocio_para_o_admin(): void
    {
        $secao = $this->secao('ajustes', $this->admin());

        $this->assertTrue($secao->recolhida);
        $this->assertSame(['Equipe e acesso', 'Negócio'], array_keys($secao->blocos()));
        $this->assertSame(
            ['usuarios.index', 'perfis-acesso.index', 'seguranca.computadores', 'seguranca.configuracoes', 'auditoria.index'],
            array_map(fn (ItemDoMenu $i): ?string => $i->rota, $secao->blocos()['Equipe e acesso']),
        );
        $this->assertSame(
            ['empresas.index', 'assinatura.index', 'formas-pagamento.index', 'categorias-produto.index', 'categorias-despesa.index'],
            array_map(fn (ItemDoMenu $i): ?string => $i->rota, $secao->blocos()['Negócio']),
        );
    }

    public function test_configuracoes_de_seguranca_viram_o_item_seguranca(): void
    {
        $seguranca = array_values(array_filter(
            $this->secao('ajustes', $this->admin())->itens,
            fn (ItemDoMenu $i): bool => $i->rota === 'seguranca.configuracoes',
        ));

        $this->assertCount(1, $seguranca);
        $this->assertSame('Segurança', $seguranca[0]->rotulo);
        $this->assertSame(['seguranca.configuracoes'], $seguranca[0]->rotasAtivas);
    }

    public function test_sem_nada_de_ajuste_o_grupo_nao_aparece(): void
    {
        $this->assertNull($this->secaoOuNull('ajustes', $this->funcionario(['cliente.ver', 'agendamento.ver'])));
    }

    public function test_formas_e_categorias_de_despesa_no_ajustes_continuam_exigindo_financeiro(): void
    {
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $rotas = array_map(fn (ItemDoMenu $i): ?string => $i->rota, $this->secao('ajustes', $contexto['usuario'])->itens);

        $this->assertNotContains('formas-pagamento.index', $rotas);
        $this->assertNotContains('categorias-despesa.index', $rotas);
        $this->assertContains('categorias-produto.index', $rotas);
    }

    public function test_contador_da_secao_soma_os_itens_de_dentro(): void
    {
        $secao = new SecaoDoMenu('ajustes', 'Ajustes', [
            new ItemDoMenu('A', '', 'dashboard', contador: 2, bloco: 'Equipe e acesso'),
            new ItemDoMenu('B', '', 'dashboard', contador: 3, bloco: 'Negócio'),
        ], recolhida: true);

        $this->assertSame(5, $secao->contador());

        $html = view('partials.menu-lateral', ['secoes' => [$secao]])->render();
        $this->assertMatchesRegularExpression('#data-contador-secao[^>]*>5<#', $html);
    }

    public function test_sem_js_o_ajustes_vem_aberto_e_o_script_fecha_fora_dele(): void
    {
        $admin = $this->admin();

        $fora = (string) $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-ajustes-fechar-ao-carregar', $fora);
        $this->assertDoesNotMatchRegularExpression('#id="menu-ajustes"[^>]*\shidden#', $fora);
        $this->assertStringContainsString('aria-controls="menu-ajustes"', $fora);

        $dentro = (string) $this->actingAs($admin)->get(route('usuarios.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-ajustes-fechar-ao-carregar', $dentro);
    }
}
