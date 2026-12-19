<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Http\Request;
use Illuminate\Session\{ArraySessionHandler, Store};
use Orchestra\Testbench\TestCase as Orchestra;
use Ricardo07g\GuardaBot\{Carimbo, GuardaBotServiceProvider};
use Ricardo07g\GuardaBot\Detectores\Armadilha;

abstract class TestCase extends Orchestra
{
    protected const TOKEN = 'token-de-teste';

    protected const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

    protected function getPackageProviders($app): array
    {
        return [GuardaBotServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('guarda-bot.modo', 'observar');
    }

    /**
     * Cabecalhos de um Chrome real num POST de formulario sobre HTTPS.
     *
     * @return array<string, string>
     */
    protected function cabecalhosDeNavegador(string $agente = self::CHROME): array
    {
        return [
            'User-Agent' => $agente,
            'Accept-Language' => 'pt-BR,pt;q=0.9',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'navigate',
        ];
    }

    /**
     * Campos da armadilha como o componente os renderiza, num formulario aberto
     * ha `$segundosAtras` segundos.
     *
     * @return array<string, string>
     */
    protected function armadilha(int $segundosAtras = 30, string $honeypot = '', ?string $token = self::TOKEN): array
    {
        return [
            (string) config('guarda-bot.armadilha.campo') => $honeypot,
            (string) config('guarda-bot.armadilha.campo_tempo') => app(Armadilha::class)
                ->carimbo(now()->subSeconds($segundosAtras)->getTimestampMs(), $token ?? ''),
        ];
    }

    /**
     * Campo de sinais do navegador como o script o envia: base64url de um JSON
     * com o carimbo, a prova (sha256 do carimbo) e, opcionalmente, bandeiras e
     * contagem de interacao.
     *
     * @param  array<string, mixed>  $sobrescrever
     * @return array<string, string>
     */
    protected function sinais(array $sobrescrever = [], ?string $token = self::TOKEN): array
    {
        $carimbo = app(Carimbo::class)->gerar(tokenDaSessao: $token ?? '');
        $carga = array_replace(['v' => 1, 'd' => $carimbo, 'p' => hash('sha256', $carimbo)], $sobrescrever);

        return [(string) config('guarda-bot.sinais_navegador.campo') => self::base64url(json_encode($carga, JSON_THROW_ON_ERROR))];
    }

    protected static function base64url(string $bruto): string
    {
        return rtrim(strtr(base64_encode($bruto), '+/', '-_'), '=');
    }

    /**
     * Request montado a mao para testar detectores sem passar por rota.
     *
     * @param  array<string, string>  $cabecalhos
     * @param  array<string, string>  $dados
     */
    protected function requisicao(array $cabecalhos, array $dados = [], string $metodo = 'POST', bool $https = true, ?string $tokenDaSessao = null): Request
    {
        $server = $https ? ['HTTPS' => 'on'] : [];

        foreach ($cabecalhos as $nome => $valor) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $nome))] = $valor;
        }

        $request = Request::create('/formulario', $metodo, $dados, server: $server);

        // O Symfony preenche User-Agent e Accept-Language por padrao; aqui o
        // teste decide exatamente o que o "cliente" enviou.
        foreach (['User-Agent', 'Accept-Language'] as $padrao) {
            if (! array_key_exists($padrao, $cabecalhos)) {
                $request->headers->remove($padrao);
            }
        }

        if ($tokenDaSessao !== null) {
            $sessao = new Store('teste', new ArraySessionHandler(120));
            $sessao->put('_token', $tokenDaSessao);
            $request->setLaravelSession($sessao);
        }

        return $request;
    }
}
