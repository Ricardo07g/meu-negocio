<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use Tests\TestCase;

/**
 * Componente do codigo de 6 digitos (<x-codigo-verificacao> e <x-ajuda-codigo>) e o que o
 * cerca: a entry do Vite e a pilha de scripts do layout de login. O comportamento do JS
 * (digitar, colar, enviar sozinho) fica a cargo do clique de verdade nas telas que o usam.
 */
class ComponenteCodigoTest extends TestCase
{
    private const TEXTO_RESTAM = ' Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.';

    public function test_componente_tem_um_campo_real_e_seis_caixas(): void
    {
        $html = (string) $this->blade('<x-codigo-verificacao name="codigo" />');

        $this->assertSame(1, substr_count($html, '<input'));
        $this->assertStringContainsString('name="codigo"', $html);
        $this->assertStringContainsString('inputmode="numeric"', $html);
        $this->assertStringContainsString('autocomplete="one-time-code"', $html);
        $this->assertStringContainsString('maxlength="6"', $html);
        $this->assertSame(6, substr_count($html, '<span class="codigo-caixa"'));
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('aria-describedby="codigo-codigo-status"', $html);
        $this->assertStringContainsString('Código de 6 dígitos', $html);
        // A classe que liga o visual das caixas e do JS: sem JS o campo real fica visivel.
        $this->assertStringNotContainsString('codigo-ativo', $html);
        $this->assertStringNotContainsString('<style', $html);
    }

    public function test_componente_mostra_tentativas_restantes(): void
    {
        $tres = (string) $this->blade('<x-codigo-verificacao :restantes="3" />');
        $uma = (string) $this->blade('<x-codigo-verificacao :restantes="1" />');
        $nenhuma = (string) $this->blade('<x-codigo-verificacao />');

        $this->assertStringContainsString('Restam 3 tentativas.'.self::TEXTO_RESTAM, $tres);
        $this->assertStringContainsString('Resta 1 tentativa.'.self::TEXTO_RESTAM, $uma);
        $this->assertStringNotContainsString('Resta', $nenhuma);
    }

    public function test_componente_mostra_o_erro_e_o_campo_exigido(): void
    {
        $html = (string) $this->blade('<x-codigo-verificacao erro="Código incorreto." exige-campo="senha" />');

        $this->assertStringContainsString('Código incorreto.', $html);
        $this->assertStringContainsString('data-exige-campo="senha"', $html);
    }

    public function test_ajuda_muda_o_rotulo_quando_chamando(): void
    {
        $normal = (string) $this->blade('<x-ajuda-codigo acao="/x" />');
        $chamando = (string) $this->blade('<x-ajuda-codigo acao="/x" :chamando="true" />');

        $this->assertStringContainsString('Precisa de ajuda?', $normal);
        $this->assertStringNotContainsString('Está com dificuldade? Veja as opções', $normal);
        $this->assertStringContainsString('Está com dificuldade? Veja as opções', $chamando);
        $this->assertStringNotContainsString('Precisa de ajuda?', $chamando);
        $this->assertStringContainsString('O código não funciona', $normal);
        $this->assertStringContainsString('Perdi ou troquei de celular', $normal);
        $this->assertStringContainsString('name="codigo_recuperacao"', $normal);
        $this->assertStringContainsString('action="/x"', $normal);
    }

    public function test_ajuda_fala_do_suporte_para_o_admin(): void
    {
        $funcionario = (string) $this->blade('<x-ajuda-codigo acao="/x" />');
        $admin = (string) $this->blade('<x-ajuda-codigo acao="/x" :admin="true" />');

        $this->assertStringContainsString('Não tem os códigos? Peça ao administrador da sua empresa para redefinir sua verificação.', $funcionario);
        $this->assertStringNotContainsString('suporte do Meu Negócio', $funcionario);
        $this->assertStringContainsString('Não tem os códigos? Fale com o suporte do Meu Negócio.', $admin);
        $this->assertStringNotContainsString('administrador da sua empresa', $admin);
    }

    public function test_entry_do_codigo_esta_no_vite(): void
    {
        $this->assertStringContainsString('resources/js/codigo-verificacao.js', (string) file_get_contents(base_path('vite.config.js')));
    }

    public function test_estilos_do_codigo_moram_no_css_importado_pelo_js(): void
    {
        $js = (string) file_get_contents(resource_path('js/codigo-verificacao.js'));
        $css = (string) file_get_contents(resource_path('css/codigo-verificacao.css'));

        $this->assertStringContainsString('codigo-verificacao.css', $js);
        $this->assertStringContainsString('.codigo-ativo .codigo-campo', $css);
    }

    /**
     * No celular (375-430 px) o card do login tem ~293 px e o SweetAlert ~315 px: a linha de 6
     * caixas nao pode ter largura fixa de 338 px. O desenho no navegador fica com o clique real.
     */
    public function test_caixas_do_codigo_sao_fluidas_no_celular(): void
    {
        $css = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/codigo-verificacao.css')));

        $this->assertMatchesRegularExpression('/\.codigo-ativo \.codigo-caixas \{[^}]*width: 100%;[^}]*max-width: 338px;/', $css);
        $this->assertMatchesRegularExpression('/\.codigo-ativo \.codigo-caixa \{[^}]*flex: 1 1 0;[^}]*min-width: 0;[^}]*max-width: 48px;[^}]*aspect-ratio: 48 \/ 56;/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.codigo-ativo \.codigo-caixa \{[^}]*(?<![-\w])width: 48px;/', $css);
    }

    public function test_layout_de_login_tem_pilha_de_scripts(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/auth.blade.php'));

        $this->assertStringContainsString("@stack('js')", $layout);
    }
}
