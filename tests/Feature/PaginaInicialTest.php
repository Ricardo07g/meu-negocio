<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Tenant\Models\Plano;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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

    public function test_planos_vem_do_banco(): void
    {
        Plano::query()->where('slug', Plano::PRO)->update(['preco_por_licenca' => 99.50, 'max_usuarios' => 20]);

        $this->get('/')->assertOk()
            ->assertSeeInOrder(['Comece grátis. Cresça quando precisar.', 'Grátis', 'R$ 0', 'Até 2 pessoas usando', 'Pro', 'R$ 99,50', 'por unidade, por mês', 'Até 20 pessoas usando'])
            ->assertSee('No plano Grátis, até 2 pessoas por unidade. No Pro, até 20.')
            ->assertSee('href="#planos"', false);
    }

    public function test_sem_planos_no_banco_a_pagina_responde_sem_a_secao(): void
    {
        Plano::query()->delete();

        $this->get('/')->assertOk()
            ->assertDontSee('Comece grátis. Cresça quando precisar.')
            ->assertDontSee('Quantas pessoas podem usar?')
            ->assertDontSee('href="#planos"', false)
            ->assertSee('Pronto para organizar seu negócio?')
            ->assertSee('Como funciona o teste grátis?');
    }

    public function test_controle_de_acesso_fala_do_administrador(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('id="controle-de-acesso"', false)
            ->assertSee('Você decide quem entra e o que cada pessoa vê')
            ->assertSee('Desligar o acesso de alguém num clique')
            ->assertSee('Histórico de quem alterou o quê')
            ->assertSee('Nota 90 de 100');
    }

    public function test_duvidas_abrem_sem_js_e_a_primeira_vem_aberta(): void
    {
        $html = (string) $this->get('/')->getContent();
        $duvidas = Str::between($html, 'id="duvidas"', '</section>');

        $this->assertSame(6, substr_count($duvidas, '<details'));
        $this->assertSame(1, substr_count($duvidas, '<details open'));
        $this->assertMatchesRegularExpression('/<details open[^>]*>\s*<summary[^>]*>\s*Como funciona o teste grátis\?/u', $duvidas);

        foreach (['Preciso instalar alguma coisa?', 'Funciona no celular?', 'Posso ter mais de uma unidade?', 'Como controlo quem acessa?', 'Quantas pessoas podem usar?'] as $pergunta) {
            $this->assertStringContainsString($pergunta, $duvidas);
        }
    }

    public function test_rodape_sem_github_nem_link_externo(): void
    {
        $html = (string) $this->get('/')->getContent();
        $rodape = Str::between($html, '<footer', '</footer>');

        foreach (['Produto', 'Acesso', 'Controle de acesso', 'Criar conta', 'Entrar', '© '.now()->year.' Meu Negócio'] as $texto) {
            $this->assertStringContainsString($texto, $rodape);
        }

        preg_match_all('/href="([^"]+)"/', $rodape, $links);
        $this->assertNotEmpty($links[1]);
        foreach ($links[1] as $link) {
            $this->assertTrue(str_starts_with($link, '#') || str_starts_with($link, url('/')), "Link externo no rodape: {$link}");
        }
    }

    public function test_secoes_nao_somem_se_o_js_da_pagina_falhar(): void
    {
        // A classe `js` (que faz .mn-reveal comecar escondido) e posta pelo proprio landing.js:
        // se ele nao carregar, nada fica invisivel.
        $this->get('/')->assertOk()->assertDontSee("classList.add('js')", false);
        $this->assertStringContainsString("classList.add('js')", (string) file_get_contents(resource_path('js/landing.js')));
    }
}
