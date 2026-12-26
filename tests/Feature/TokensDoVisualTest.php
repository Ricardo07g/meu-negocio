<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * O visual novo das telas publicas tem UMA fonte de cores, fontes e medidas: public/css/mn-tokens.css
 * (pedido do dono). Trocar um canto, uma altura ou o tamanho do texto de leitura nao pode exigir
 * cacar valores espalhados — e o texto precisa ser legivel para um publico mais velho.
 */
class TokensDoVisualTest extends TestCase
{
    public function test_camada_das_telas_de_entrada_nao_tem_canto_altura_nem_texto_soltos(): void
    {
        $css = (string) file_get_contents(public_path('css/mn-entrada.css'));

        $this->assertDoesNotMatchRegularExpression('/border-radius:\s*\d+px/', $css, 'Canto solto: use var(--mn-raio-*).');
        $this->assertDoesNotMatchRegularExpression('/min-height:\s*\d+px/', $css, 'Altura solta: use var(--mn-altura-*).');
        $this->assertDoesNotMatchRegularExpression('/font-size:\s*1[2356]px/', $css, 'Tamanho de texto solto: use var(--mn-texto-*).');
    }

    public function test_pagina_inicial_nao_tem_canto_altura_nem_texto_soltos(): void
    {
        foreach (glob(resource_path('views/landing/*.blade.php')) ?: [] as $parte) {
            $conteudo = (string) file_get_contents($parte);

            $this->assertDoesNotMatchRegularExpression('/\brounded-\[/', $conteudo, basename($parte).': canto solto (use rounded-cartao, rounded-3xl...).');
            $this->assertDoesNotMatchRegularExpression('/\btext-\[1[2-7]px\]/', $conteudo, basename($parte).': texto solto (use text-leitura, text-rotulo...).');
            $this->assertDoesNotMatchRegularExpression('/\bh-\[5\dpx\]/', $conteudo, basename($parte).': altura de botao solta (use h-botao, h-alvo).');
        }
    }

    public function test_cinza_e_textos_sobre_o_azul_tem_contraste_de_leitura(): void
    {
        $tokens = $this->tokens();

        // WCAG AA para texto comum: 4,5 para 1.
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-cinza'], $tokens['--mn-branco']), '--mn-cinza no branco');
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-cinza'], $tokens['--mn-fundo']), '--mn-cinza no fundo');
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-tinta-suave'], $tokens['--mn-fundo']), '--mn-tinta-suave no fundo');
        // O ponto mais claro do degrade do painel azul e o inicio.
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-no-azul-texto'], $tokens['--mn-degrade-inicio']), '--mn-no-azul-texto no painel');
    }

    public function test_camada_do_painel_so_usa_tokens(): void
    {
        $css = (string) file_get_contents(public_path('css/mn-painel.css'));

        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $css, 'Cor solta: use var(--mn-*).');
        $this->assertDoesNotMatchRegularExpression('/\brgba?\(\s*\d/i', $css, 'Cor solta: use var(--mn-*-rgb).');
        $this->assertDoesNotMatchRegularExpression('/border-radius:\s*\d+px/', $css, 'Canto solto: use var(--mn-raio-*).');
        // 1px e o "so para leitor de tela" (some da vista, continua lido), nao uma medida do visual.
        $this->assertDoesNotMatchRegularExpression('/(min-)?height:\s*(?!1px\b)\d+px/', $css, 'Altura solta: use var(--mn-altura-*).');
        $this->assertDoesNotMatchRegularExpression('/font-size:\s*1[2-7]px/', $css, 'Tamanho de texto solto: use var(--mn-texto-*).');
    }

    public function test_paginas_de_erro_so_usam_tokens(): void
    {
        $css = (string) file_get_contents(public_path('css/mn-erro.css'));

        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $css, 'Cor solta: use var(--mn-*).');
        $this->assertDoesNotMatchRegularExpression('/\brgba?\(\s*\d/i', $css, 'Cor solta: use var(--mn-*-rgb).');
        $this->assertDoesNotMatchRegularExpression('/border-radius:\s*\d+px/', $css, 'Canto solto: use var(--mn-raio-*).');
        $this->assertDoesNotMatchRegularExpression('/(min-)?height:\s*(?!1px\b)\d+px/', $css, 'Altura solta: use var(--mn-altura-*).');
        $this->assertDoesNotMatchRegularExpression('/font-size:\s*\d+px/', $css, 'Tamanho de texto solto: use var(--mn-texto-*).');
    }

    /** O numero do erro e o unico lugar em que o codigo aparece: texto grande pede 3 para 1 em toda a faixa. */
    public function test_degrade_do_numero_do_erro_tem_contraste_de_texto_grande(): void
    {
        $tokens = $this->tokens();
        preg_match('/--mn-degrade-erro:([^;]+);/', (string) file_get_contents(public_path('css/mn-tokens.css')), $degrade);
        preg_match_all('/var\((--mn-[a-z0-9-]+)\)/', $degrade[1] ?? '', $cores);

        $this->assertNotEmpty($cores[1]);
        foreach ($cores[1] as $cor) {
            foreach (['--mn-fundo', '--mn-malha-azul', '--mn-malha-verde'] as $fundo) {
                $this->assertGreaterThanOrEqual(3.0, $this->contraste($tokens[$cor], $tokens[$fundo]), "{$cor} sobre {$fundo}");
            }
        }
    }

    public function test_camadas_so_usam_tokens_que_existem(): void
    {
        // var(--mn-nome-errado) nao quebra nada no navegador: a regra so some, calada.
        preg_match_all('/(--mn-[a-z0-9-]+)\s*:/', (string) file_get_contents(public_path('css/mn-tokens.css')), $m);
        $definidos = $m[1];
        foreach (['css/mn-painel.css', 'css/mn-entrada.css', 'css/mn-erro.css'] as $arquivo) {
            preg_match_all('/var\((--mn-[a-z0-9-]+)/', (string) file_get_contents(public_path($arquivo)), $usados);
            $faltando = array_values(array_diff(array_unique($usados[1]), $definidos));
            $this->assertSame([], $faltando, "{$arquivo} usa token que nao existe em mn-tokens.css");
        }
    }

    public function test_camada_do_painel_nao_reaproveita_classe_de_outra_folha_das_telas_logadas(): void
    {
        // As folhas do Vite das telas logadas (venda, codigo de 6 digitos...) nao tem escopo: uma
        // classe com o mesmo nome na camada da moldura muda a tela delas calada (.mn-pilula da venda).
        $classes = fn (string $css): array => preg_match_all('/\.(mn-[a-z0-9-]+)/', $css, $m) ? array_unique($m[1]) : [];
        $daCamada = $classes((string) file_get_contents(public_path('css/mn-painel.css')));

        $folhas = [...(glob(resource_path('css/*.css')) ?: []), public_path('css/mn-admin.css'), public_path('css/mn-tipografia.css')];
        foreach ($folhas as $arquivo) {
            if (basename($arquivo) === 'landing.css') {
                continue; // so a pagina inicial, fora do layout logado
            }
            $repetidas = array_values(array_intersect($daCamada, $classes((string) file_get_contents($arquivo))));
            $this->assertSame([], $repetidas, basename($arquivo).' ja usa estas classes');
        }
    }

    public function test_contador_e_item_ativo_do_menu_tem_contraste(): void
    {
        $tokens = $this->tokens();

        // Contador do menu: numero branco na pilula vermelha. Item ativo: texto azul-700 na pilula branca.
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-vermelho-500'], $tokens['--mn-branco']), 'contador');
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-azul-700'], $tokens['--mn-branco']), 'item ativo');
        // Texto do menu sobre o fim (mais escuro) do degrade tambem.
        $this->assertGreaterThanOrEqual(4.5, $this->contraste($tokens['--mn-no-azul-texto'], $tokens['--mn-degrade-fim']), 'menu no fim do degrade');
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        preg_match_all('/(--mn-[a-z0-9-]+):\s*(#[0-9a-f]{3,6})\b/i', (string) file_get_contents(public_path('css/mn-tokens.css')), $m);

        return array_combine($m[1], $m[2]);
    }

    private function contraste(string $a, string $b): float
    {
        [$claro, $escuro] = [max($this->luminancia($a), $this->luminancia($b)), min($this->luminancia($a), $this->luminancia($b))];

        return ($claro + 0.05) / ($escuro + 0.05);
    }

    private function luminancia(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $canal = static function (string $par): float {
            $c = hexdec($par) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $canal(substr($hex, 0, 2)) + 0.7152 * $canal(substr($hex, 2, 2)) + 0.0722 * $canal(substr($hex, 4, 2));
    }
}
