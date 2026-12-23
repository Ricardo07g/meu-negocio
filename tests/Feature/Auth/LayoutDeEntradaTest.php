<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layout das telas de entrada (spec 2026-12-23, secao 4): painel azul da marca, cartao e a camada
 * visual propria (`mn-entrada.css`) por cima do Bootstrap e do tema, que continuam carregados.
 */
class LayoutDeEntradaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tela_de_entrada_usa_o_layout_novo(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('class="mn-entrada"', false)
            ->assertSeeInOrder(['css/mn-tokens.css', 'css/mn-entrada.css'], false)
            ->assertSee('js/mn-entrada.js', false)
            ->assertSee('fonts.googleapis.com/css2?family=Bricolage+Grotesque', false)
            ->assertDontSee('auth-minimal-wrapper', false);
    }

    public function test_logo_leva_a_pagina_inicial_fora_das_telas_sem_saida(): void
    {
        $this->get(route('login'))->assertSee('href="'.route('home').'"', false);
    }

    public function test_tela_sem_voltar_ao_site_nao_tem_link_para_a_pagina_inicial(): void
    {
        // O link do e-mail do computador e publico e usa `sem-voltar-ao-site`; sem assinatura, cai no estado invalido (410).
        $this->get(route('computador.email.mostrar', ['autorizacao' => 999999]))->assertStatus(410)
            ->assertSee('Link inválido')
            ->assertDontSee('href="'.route('home').'"', false)
            ->assertDontSee('Voltar ao site');
    }

    public function test_aviso_de_sucesso_aparece_no_cartao(): void
    {
        $this->withSession(['sucesso' => 'Tudo certo por aqui.'])
            ->get(route('login'))
            ->assertSeeInOrder(['class="mn-entrada-cartao', 'role="alert"', 'Tudo certo por aqui.'], false);
    }

    public function test_camada_das_telas_de_entrada_usa_so_as_variaveis_do_visual(): void
    {
        // Cor nova entra em public/css/mn-tokens.css; a camada so usa var(--mn-*). Trocar uma cor
        // nao pode exigir cacar valores espalhados.
        $css = (string) file_get_contents(public_path('css/mn-entrada.css'));

        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(\s*\d/i', $css);
        $this->assertStringContainsString('--mn-azul-500:', (string) file_get_contents(public_path('css/mn-tokens.css')));
    }
}
