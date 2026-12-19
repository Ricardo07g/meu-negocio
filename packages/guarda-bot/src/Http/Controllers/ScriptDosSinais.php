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
    /** Versao quando o arquivo nao pode ser lido: a tag ainda renderiza. */
    public const VERSAO_SEM_ARQUIVO = '0';

    /** @var array<string, string> caminho => versao */
    private static array $versoes = [];

    /**
     * @param  string|null  $arquivo  null = o script do pacote (outro caminho so em teste)
     */
    public function __construct(private readonly ?string $arquivo = null) {}

    public function __invoke(): Response
    {
        $conteudo = self::ler($this->arquivo ?? self::caminho());

        // Arquivo sumido ou ilegivel: erro sem cache. Um 200 vazio guardado por
        // um ano deixaria todo POST em `sem_prova_js` ate a URL mudar.
        if ($conteudo === null) {
            return new Response('', Response::HTTP_INTERNAL_SERVER_ERROR, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return new Response($conteudo, Response::HTTP_OK, [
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
     * arquivo so muda com deploy). Sem arquivo, `VERSAO_SEM_ARQUIVO`: a
     * renderizacao da pagina nunca quebra por causa dele.
     *
     * @param  string|null  $arquivo  null = o script do pacote (outro caminho so em teste)
     */
    public static function versao(?string $arquivo = null): string
    {
        $arquivo ??= self::caminho();

        if (! isset(self::$versoes[$arquivo])) {
            $hash = is_file($arquivo) && is_readable($arquivo) ? md5_file($arquivo) : false;
            self::$versoes[$arquivo] = $hash === false ? self::VERSAO_SEM_ARQUIVO : substr($hash, 0, 12);
        }

        return self::$versoes[$arquivo];
    }

    private static function ler(string $arquivo): ?string
    {
        if (! is_file($arquivo) || ! is_readable($arquivo)) {
            return null;
        }

        $conteudo = file_get_contents($arquivo);

        return $conteudo === false ? null : $conteudo;
    }
}
