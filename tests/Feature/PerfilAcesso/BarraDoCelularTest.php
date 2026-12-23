<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Menu\{BarraDoCelular, ItemDoMenu, SecaoDoMenu};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A barra azul do celular (visual novo, etapa 2): Inicio, Agenda, Vendas e Caixa, so os que o menu
 * da pessoa tem, e o "Menu" sempre no fim. A barra nao repete regra: le o menu.
 */
class BarraDoCelularTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissoes
     */
    private function funcionario(array $permissoes, string $planoSlug = Plano::PRO): Usuario
    {
        $this->app['auth']->forgetGuards();
        $contexto = $this->criarRede(planoSlug: $planoSlug);
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Funcionario');
        $usuario->givePermissionTo($permissoes);

        return $usuario;
    }

    private function barraDe(Usuario $usuario): string
    {
        $html = (string) $this->actingAs($usuario)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<nav class="mn-barra"[^>]*>.*?</nav>#s', $html, $barra), 'a barra do celular');

        return $barra[0];
    }

    public function test_barra_segue_os_itens_do_menu(): void
    {
        $recepcao = $this->barraDe($this->funcionario(['agendamento.ver', 'cliente.ver']));
        $this->assertStringContainsString(route('agenda.index'), $recepcao);
        $this->assertStringContainsString(route('vendas.index'), $recepcao);
        $this->assertStringNotContainsString(route('caixas.index'), $recepcao);

        $financeiro = $this->barraDe($this->funcionario(['financeiro.ver']));
        $this->assertStringContainsString(route('caixas.index'), $financeiro);
        $this->assertStringNotContainsString(route('agenda.index'), $financeiro);
    }

    public function test_caixa_some_da_barra_no_plano_gratis(): void
    {
        $this->assertStringNotContainsString(
            route('caixas.index'),
            $this->barraDe($this->funcionario(['financeiro.ver'], Plano::GRATIS)),
        );
    }

    public function test_sem_permissao_sobram_inicio_e_menu(): void
    {
        $barra = $this->barraDe($this->funcionario([]));

        $this->assertSame(2, substr_count($barra, 'class="mn-barra-item'));
        $this->assertStringContainsString(route('dashboard'), $barra);
        $this->assertStringContainsString('data-menu-abrir', $barra);
    }

    public function test_admin_ve_os_cinco_na_ordem(): void
    {
        $barra = $this->barraDe($this->criarRedeAutenticada()['usuario']);

        $this->assertSame(5, substr_count($barra, 'class="mn-barra-item'));
        preg_match_all('#href="([^"]+)"#', $barra, $m);
        $this->assertSame(
            [route('dashboard'), route('agenda.index'), route('vendas.index'), route('caixas.index'), '#menu-principal'],
            $m[1],
        );
    }

    public function test_menu_da_barra_abre_a_gaveta_tambem_sem_js(): void
    {
        $html = (string) $this->actingAs($this->criarRedeAutenticada()['usuario'])->get(route('dashboard'))->getContent();

        // Sem JS, o link leva ao #menu-principal e o CSS (:target) mostra a gaveta; o "Fechar" volta a "#".
        $this->assertMatchesRegularExpression('#<a class="mn-barra-item" href="\#menu-principal" data-menu-abrir aria-controls="menu-principal" aria-expanded="false">#', $html);
        $this->assertMatchesRegularExpression('#<nav class="mn-menu" id="menu-principal".*?data-menu-fechar#s', $html);
        $this->assertStringContainsString('data-menu-escurecer', $html);
    }

    public function test_barra_pega_os_itens_pela_rota_sem_repetir_a_regra(): void
    {
        $inicio = new ItemDoMenu('Início', 'feather-grid', 'dashboard');
        $caixa = new ItemDoMenu('Caixa', 'feather-inbox', 'caixas.index');
        $clientes = new ItemDoMenu('Clientes', 'feather-users', 'clientes.index');
        $secoes = [
            new SecaoDoMenu('inicio', null, [$inicio]),
            new SecaoDoMenu('dia-a-dia', 'Dia a dia', [$caixa]),
            new SecaoDoMenu('clientes', 'Clientes', [$clientes]),
        ];

        $this->assertSame([$inicio, $caixa], BarraDoCelular::para($secoes));
    }
}
