<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Support;

use Illuminate\Support\Facades\Log;

/**
 * Monta o `guarda-bot.volume:{balde},{suave},{duro},{janela}` das rotas a partir de
 * config/seguranca.php (`volume`). O middleware do pacote recusa parametro invalido com
 * excecao — em toda requisicao do balde, ate em `observar` —, entao o valor vindo do ambiente e
 * conferido aqui: tres inteiros positivos com duro >= suave. Se nao servir, vale o padrao
 * (`volume_padrao`) e o canal `seguranca` recebe um aviso.
 *
 * Roda ao registrar as rotas (routes/web.php): sem `route:cache`, a cada requisicao.
 */
final class LimitesDeVolume
{
    public static function middleware(string $balde): string
    {
        return 'guarda-bot.volume:'.$balde.','.self::limites($balde);
    }

    private static function limites(string $balde): string
    {
        $valor = config("seguranca.volume.{$balde}");
        $limites = self::normalizar($valor);

        if ($limites !== null) {
            return $limites;
        }

        $padrao = (string) config("seguranca.volume_padrao.{$balde}");

        Log::channel(config('seguranca.log_canal'))->warning('Limite de volume mal configurado: usando o padrão', [
            'evento' => 'seguranca.volume_mal_configurado',
            'balde' => $balde,
            'valor' => is_scalar($valor) ? (string) $valor : get_debug_type($valor),
            'padrao' => $padrao,
        ]);

        return $padrao;
    }

    /** "suave,duro,janela" sem espacos, ou null quando o valor nao serve. */
    private static function normalizar(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $partes = explode(',', $valor);

        if (count($partes) !== 3) {
            return null;
        }

        $numeros = [];

        foreach ($partes as $parte) {
            $numero = filter_var(trim($parte), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($numero === false) {
                return null;
            }

            $numeros[] = $numero;
        }

        [$suave, $duro, $janela] = $numeros;

        return $duro >= $suave ? "{$suave},{$duro},{$janela}" : null;
    }
}
