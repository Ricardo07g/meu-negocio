<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Monta o termo de uma busca "contem" para `whereLike`/`orWhereLike`.
 *
 * O que o usuario digita e texto, nao padrao: `%`, `_` e `\` sao escapados com `\`, o escape
 * padrao do LIKE/ILIKE no Postgres. A diferenca de maiuscula/minuscula fica com o `whereLike`,
 * que vira `ilike` no Postgres.
 */
final class Busca
{
    public static function termo(string $texto): string
    {
        return '%'.addcslashes($texto, '\\%_').'%';
    }
}
