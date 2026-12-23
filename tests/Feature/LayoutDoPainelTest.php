<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A moldura das telas logadas (layouts/app): o visual novo vem dos tokens centrais e de uma camada
 * propria por cima do tema, que continua carregado para o miolo das telas.
 */
class LayoutDoPainelTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    public function test_layout_logado_carrega_tokens_antes_da_camada_do_painel(): void
    {
        $this->criarRedeAutenticada();
        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('<body class="mn-painel"', $html);
        $tema = strpos($html, 'assets/css/theme.min.css');
        $tokens = strpos($html, 'css/mn-tokens.css');
        $painel = strpos($html, 'css/mn-painel.css');
        $this->assertNotFalse($tema);
        $this->assertNotFalse($tokens, 'os tokens precisam carregar no layout logado');
        $this->assertNotFalse($painel, 'a camada da moldura precisa carregar no layout logado');
        $this->assertLessThan($tokens, $tema, 'o tema vem antes dos tokens');
        $this->assertLessThan($painel, $tokens, 'os tokens vem antes da camada');
    }

    public function test_faixa_de_cima_mostra_o_titulo_e_a_trilha_que_leva_de_volta(): void
    {
        $this->criarRedeAutenticada();

        $html = (string) $this->get(route('clientes.create'))->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="mn-topo-titulo">Novo Cliente</h1>', $html);
        $this->assertMatchesRegularExpression('#<ol class="mn-trilha" aria-label="Você está em">.*?href="'.preg_quote(route('clientes.index'), '#').'"#s', $html);
    }

    public function test_trilha_que_so_repete_o_titulo_nao_aparece(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('clientes.index'))->assertOk()
            ->assertSee('<h1 class="mn-topo-titulo">Clientes</h1>', false)
            ->assertDontSee('class="mn-trilha"', false);
    }

    public function test_cabecalho_antigo_sumiu(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('<header class="mn-topo"', false)
            ->assertDontSee('nxl-header', false)
            ->assertDontSee('menu-mini-button', false)
            ->assertDontSee('menu-expend-button', false)
            ->assertDontSee('themeToggle', false)
            ->assertDontSee('app-skin-dark', false)
            ->assertDontSee('class="page-header"', false)
            ->assertDontSee('minimenu', false);
    }

    public function test_pessoa_no_topo_tem_nome_perfil_meu_perfil_e_sair(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<div class="mn-pessoa">.*?</form>#s', $html, $pessoa));
        $this->assertStringContainsString($contexto['usuario']->nome, $pessoa[0]);
        $this->assertStringContainsString('Admin', $pessoa[0]);
        $this->assertStringContainsString('data-bs-toggle="dropdown"', $pessoa[0]);
        $this->assertStringContainsString('href="'.route('perfil.index').'"', $pessoa[0]);
        $this->assertStringContainsString('action="'.route('logout').'"', $pessoa[0]);
    }

    public function test_avisos_de_flash_usam_o_estilo_novo_sem_mudar_o_texto(): void
    {
        $this->criarRedeAutenticada();

        $this->withSession(['sucesso' => 'Cliente salvo.', 'erro' => 'Não deu certo.', 'info' => 'Para saber.'])
            ->get(route('clientes.index'))->assertOk()
            ->assertSeeInOrder(['mn-aviso mn-aviso-verde', 'Cliente salvo.'], false)
            ->assertSeeInOrder(['mn-aviso mn-aviso-vermelho', 'Não deu certo.'], false)
            ->assertSeeInOrder(['mn-aviso mn-aviso-azul', 'Para saber.'], false);
    }
}
