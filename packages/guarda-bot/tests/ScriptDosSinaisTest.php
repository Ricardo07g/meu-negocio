<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Support\Facades\Route;

class ScriptDosSinaisTest extends TestCase
{
    public function test_rota_do_script_devolve_javascript_cacheavel(): void
    {
        $resposta = $this->get(route('guarda-bot.sinais'))->assertOk();

        $this->assertStringStartsWith('text/javascript', (string) $resposta->headers->get('Content-Type'));

        $cache = (string) $resposta->headers->get('Cache-Control');
        $this->assertStringContainsString('max-age=31536000', $cache);
        $this->assertStringContainsString('immutable', $cache);
        $this->assertStringContainsString('public', $cache);

        $resposta->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('GuardaBot', (string) $resposta->getContent());
    }

    public function test_rota_responde_no_caminho_configurado(): void
    {
        $this->assertStringEndsWith('/guarda-bot/sinais', route('guarda-bot.sinais'));
    }

    public function test_rota_nao_abre_sessao_nem_grava_cookie(): void
    {
        $resposta = $this->get(route('guarda-bot.sinais'))->assertOk();

        $this->assertFalse($resposta->headers->has('Set-Cookie'));
        $this->assertSame([], $resposta->headers->getCookies());

        // Fora do grupo `web`: sem StartSession, o arquivo cacheavel nao depende
        // de sessao nem a cria para quem so baixou o script.
        $rota = Route::getRoutes()->getByName('guarda-bot.sinais');
        $this->assertNotNull($rota);
        $this->assertNotContains('web', $rota->gatherMiddleware());
    }
}
