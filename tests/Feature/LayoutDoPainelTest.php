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
}
