<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Monta o termo de uma busca "contem" para `whereLike`/`orWhereLike`.
 *
 * O que o usuario digita e texto, nao padrao: `%`, `_` e `\` sao escapados com `\`, o escape
 * padrao do LIKE/ILIKE no Postgres. A diferenca de maiuscula/minuscula fica com o `whereLike`,
 * que vira `ilike` no Postgres.
 *
 * No SQLite o LIKE so usa `\` como escape com `ESCAPE` explicito, que o `whereLike` nao emite:
 * la o termo segue sem escape (curinga digitado continua curinga, como antes) ate a troca de banco.
 */
final class Busca
{
    public static function termo(string $texto, ?string $driver = null): string
    {
        $driver ??= DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            return "%{$texto}%";
        }

        return '%'.addcslashes($texto, '\\%_').'%';
    }

    /**
     * O termo pode ser comparado com uma coluna `id` (bigint)? So digitos e ate 18 caracteres,
     * que sempre cabem num bigint: texto ("ana") ou numero grande (linha digitavel de boleto)
     * faz o Postgres recusar a consulta.
     */
    public static function pareceId(string $texto): bool
    {
        return strlen($texto) <= 18 && ctype_digit($texto);
    }
}
