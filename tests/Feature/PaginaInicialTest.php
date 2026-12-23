<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Pagina inicial no visual novo (spec 2026-12-23, secao 6).
 */
class PaginaInicialTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A pagina usa @vite; sem manifest (a CI nao builda) o Vite lancaria excecao.
        $this->withoutVite();
        $this->garantirSeedsBase();
    }

    public function test_mostra_as_secoes_de_cima_na_ordem(): void
    {
        $this->get('/')->assertOk()->assertSeeInOrder([
            'Recursos', 'Por dentro', 'Controle de acesso', 'Planos', 'Dúvidas',
            '15 dias do plano Pro grátis, sem cartão', 'Tudo do seu negócio',
            'Feito para quem atende e vende todo dia', 'Do agendamento ao caixa, sem trocar de sistema',
            'E também', 'Veja como é usar no dia a dia', 'Comece em três passos',
        ]);
    }

    public function test_caixa_e_maquininha_levam_o_selo_pro(): void
    {
        $html = (string) $this->get('/')->getContent();

        foreach (['Caixa do dia', 'Financeiro', 'Estoque', 'Análise da carteira por IA', 'Taxa da maquininha por forma de pagamento', 'Recebíveis do cartão'] as $recurso) {
            $this->assertMatchesRegularExpression(
                '/'.preg_quote($recurso, '/').'\s*<span class="mn-selo-pro" data-pro>Pro<\/span>/u',
                $html,
                "\"{$recurso}\" e do plano Pro e precisa do selo."
            );
        }

        $this->assertDoesNotMatchRegularExpression('/Vendas\s*<span class="mn-selo-pro"/u', $html);
        $this->assertDoesNotMatchRegularExpression('/Agenda por profissional\s*<span class="mn-selo-pro"/u', $html);
    }

    public function test_abas_do_por_dentro_funcionam_sem_js(): void
    {
        $html = (string) $this->get('/')->getContent();

        $this->assertSame(4, substr_count($html, 'role="tabpanel"'));
        $this->assertSame(4, substr_count($html, 'role="tab"'));
        // O atributo `hidden` (nao a classe `overflow-hidden`): sem JS, os quatro paineis aparecem.
        $this->assertDoesNotMatchRegularExpression('/role="tabpanel"[^>]*\shidden[\s>=]/', $html);
    }

    public function test_nao_fala_de_github_dados_nem_defesas(): void
    {
        $this->get('/')->assertOk()
            ->assertDontSee('GitHub')->assertDontSee('github.com', false)
            ->assertDontSee('código aberto')->assertDontSee('CPF')->assertDontSee('robô');
    }

    public function test_entrar_aparece_no_cabecalho_do_celular(): void
    {
        $html = (string) $this->get('/')->getContent();

        $this->assertMatchesRegularExpression('/<a href="'.preg_quote(route('login'), '/').'" class="(?![^"]*\bhidden\b)[^"]*" data-entrar-cabecalho>/', $html);
    }

    public function test_usa_as_cores_do_arquivo_de_tokens(): void
    {
        $this->get('/')->assertSeeInOrder(['css/mn-tokens.css', 'Meu Negócio'], false);

        $css = (string) file_get_contents(resource_path('css/landing.css'));
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(\s*\d/i', $css, 'Cor nova entra em public/css/mn-tokens.css.');

        foreach (glob(resource_path('views/landing/*.blade.php')) ?: [] as $parte) {
            $this->assertStringNotContainsString('[#', (string) file_get_contents($parte), basename($parte).' tem cor solta numa classe.');
        }
    }
}
