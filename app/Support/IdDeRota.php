<?php

declare(strict_types=1);

namespace App\Support;

/**
 * O que conta como id na URL: so digitos, ate 18. Texto (`/clientes/abc`, `/clientes/create`) ou
 * numero que estoura o bigint iam ao Postgres como estavam e derrubavam a consulta (SQLSTATE 22P02
 * e 22003) — a pessoa via erro 500 em vez de "pagina nao encontrada".
 *
 * Duas portas usam a mesma regra: o route-model binding (`App\Traits\ResolveIdNumericoNaRota`) e os
 * parametros crus (`->where('id', IdDeRota::PADRAO)` em `routes/web.php`). 18 digitos cabem no
 * bigint (ate 9,2 x 10^18) e no `int` do PHP, entao nem o banco nem a assinatura do controller
 * recebem um valor que nao suportam.
 */
final class IdDeRota
{
    public const PADRAO = '[0-9]{1,18}';

    public static function aceita(mixed $valor): bool
    {
        if (is_int($valor)) {
            return $valor >= 0;
        }

        return is_string($valor) && preg_match('/^'.self::PADRAO.'$/', $valor) === 1;
    }
}
