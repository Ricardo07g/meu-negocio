<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Percentual para a tela, sem zeros inuteis: "10%", "7,5%", "8,7%", "0%".
 */
final class Percentual
{
    public static function texto(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 2, ',', '.'), '0'), ',').'%';
    }
}
