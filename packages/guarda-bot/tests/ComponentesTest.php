<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Session\{ArraySessionHandler, Store};
use Illuminate\Support\Facades\Blade;
use Ricardo07g\GuardaBot\{Carimbo, Sinal};
use Ricardo07g\GuardaBot\Detectores\{Armadilha, SinaisDoNavegador};

class ComponentesTest extends TestCase
{
    public function test_armadilha_renderiza_honeypot_fora_da_tela_e_carimbo_valido(): void
    {
        $html = Blade::render('<x-guarda-bot::armadilha />');

        $this->assertStringContainsString('name="website"', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertMatchesRegularExpression('/name="guarda_bot_t"\s+value="([^"]+)"/', $html);

        // O carimbo renderizado e aceito pelo detector (depois do tempo minimo).
        preg_match('/name="guarda_bot_t"\s+value="([^"]+)"/', $html, $m);
        $this->travel(5)->seconds();
        $sinais = app(Armadilha::class)->avaliar($this->requisicao(
            $this->cabecalhosDeNavegador(),
            ['website' => '', 'guarda_bot_t' => html_entity_decode($m[1])],
        ));

        $this->assertSame([], array_map(fn (Sinal $s): string => $s->motivo, $sinais));
    }

    public function test_armadilha_some_com_o_modo_desligado(): void
    {
        config(['guarda-bot.modo' => 'desligado']);

        $this->assertSame('', trim(Blade::render('<x-guarda-bot::armadilha />')));
    }

    public function test_turnstile_so_renderiza_com_as_chaves(): void
    {
        $this->assertStringNotContainsString('cf-turnstile', Blade::render('<x-guarda-bot::turnstile />'));

        config([
            'guarda-bot.turnstile.site_key' => 'chave-publica-de-teste',
            'guarda-bot.turnstile.secret_key' => 'chave-secreta-de-teste',
        ]);

        $html = Blade::render('<x-guarda-bot::turnstile />');

        $this->assertStringContainsString('data-sitekey="chave-publica-de-teste"', $html);
        $this->assertStringContainsString('challenges.cloudflare.com/turnstile/v0/api.js', $html);
    }

    public function test_componente_sinais_renderiza_script_externo_com_desafio_valido(): void
    {
        // Sessao na requisicao atual: o desafio sai vinculado ao token dela.
        $sessao = new Store('teste', new ArraySessionHandler(120));
        $sessao->put('_token', self::TOKEN);
        request()->setLaravelSession($sessao);

        $html = Blade::render('<x-guarda-bot::sinais />');

        $this->assertMatchesRegularExpression('#<script src="[^"]*/guarda-bot/sinais\?v=[0-9a-f]{12}"#', $html);
        $this->assertMatchesRegularExpression('/\sdefer\s/', $html);
        $this->assertStringContainsString('data-campo="guarda_bot_s"', $html);
        $this->assertStringContainsString('data-cabecalho="X-Guarda-Bot"', $html);
        $this->assertStringContainsString('data-campo-tempo="guarda_bot_t"', $html);

        $this->assertSame(1, preg_match('/data-desafio="([^"]+)"/', $html, $m));
        $desafio = html_entity_decode($m[1]);
        $leitura = app(Carimbo::class)->ler($desafio, $this->requisicao($this->cabecalhosDeNavegador(), tokenDaSessao: self::TOKEN));

        $this->assertNotNull($leitura);
        $this->assertTrue($leitura->daMesmaSessao);

        // A carga que o script monta com esse desafio e aceita pelo detector.
        $carga = self::base64url(json_encode(['v' => 1, 'd' => $desafio, 'p' => hash('sha256', $desafio), 'a' => [], 'i' => ['c' => 2, 's' => 0]], JSON_THROW_ON_ERROR));
        $sinais = app(SinaisDoNavegador::class)->avaliar($this->requisicao(
            $this->cabecalhosDeNavegador(),
            ['guarda_bot_s' => $carga],
            tokenDaSessao: self::TOKEN,
        ));

        $this->assertSame([], $sinais);
    }

    public function test_versao_do_script_acompanha_o_conteudo_do_arquivo(): void
    {
        $html = Blade::render('<x-guarda-bot::sinais />');
        $esperada = substr((string) md5_file(dirname(__DIR__).'/resources/js/sinais.js'), 0, 12);

        $this->assertStringContainsString('guarda-bot/sinais?v='.$esperada.'"', $html);
    }

    public function test_componente_sinais_nao_tem_script_inline_nem_atributo_on(): void
    {
        $html = Blade::render('<x-guarda-bot::sinais />');

        preg_match_all('/<script\b[^>]*>/i', $html, $tags);
        $this->assertNotEmpty($tags[0]);

        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('src=', $tag, "Script inline nao passa na CSP estrita: {$tag}");
        }

        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $html);
    }

    public function test_sinais_some_com_o_modo_desligado(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'desligado']);

        $this->assertSame('', trim(Blade::render('<x-guarda-bot::sinais />')));
    }

    public function test_armadilha_inclui_os_sinais_uma_vez_mesmo_com_dois_formularios(): void
    {
        $html = Blade::render(
            '<form method="POST"><x-guarda-bot::armadilha /></form>'
            .'<form method="POST"><x-guarda-bot::armadilha /></form>',
        );

        $this->assertSame(1, substr_count($html, 'guarda-bot/sinais'));
        $this->assertSame(2, substr_count($html, 'name="guarda_bot_t"'));
    }

    public function test_armadilha_continua_sem_o_script_quando_so_os_sinais_estao_desligados(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'desligado']);

        $html = Blade::render('<x-guarda-bot::armadilha />');

        $this->assertStringContainsString('name="guarda_bot_t"', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_protecao_junta_armadilha_e_turnstile(): void
    {
        config([
            'guarda-bot.turnstile.site_key' => 'chave-publica-de-teste',
            'guarda-bot.turnstile.secret_key' => 'chave-secreta-de-teste',
        ]);

        $html = Blade::render('<x-guarda-bot::protecao />');

        $this->assertStringContainsString('name="website"', $html);
        $this->assertStringContainsString('cf-turnstile', $html);
    }
}
