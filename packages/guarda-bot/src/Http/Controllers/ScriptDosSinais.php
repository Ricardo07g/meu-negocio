<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serve o script dos sinais do navegador (`resources/js/sinais.js`) pela
 * propria origem da aplicacao: cabe numa CSP `script-src 'self'` sem nonce e
 * sem depender de `vendor:publish` nem do build de assets do hospedeiro.
 *
 * A rota fica fora do grupo `web` (sem sessao nem cookie). O componente
 * <x-guarda-bot::sinais /> poe `?v=` com o hash do arquivo, entao o cache pode
 * ser de um ano: arquivo novo, URL nova.
 */
final class ScriptDosSinais
{
    private static ?string $versao = null;

    public function __invoke(): Response
    {
        return new Response((string) file_get_contents(self::caminho()), Response::HTTP_OK, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function caminho(): string
    {
        return dirname(__DIR__, 3).'/resources/js/sinais.js';
    }

    /**
     * 12 primeiros hex do md5 do arquivo, calculado uma vez por processo (o
     * arquivo so muda com deploy).
     */
    public static function versao(): string
    {
        return self::$versao ??= substr((string) md5_file(self::caminho()), 0, 12);
    }
}
