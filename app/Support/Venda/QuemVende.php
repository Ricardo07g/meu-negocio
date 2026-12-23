<?php

declare(strict_types=1);

namespace App\Support\Venda;

use App\Modules\Usuario\Models\Usuario;

/**
 * Quem esta registrando a venda (o usuario logado) e o limite de desconto dele na hora — o que
 * o titulo guarda para a listagem e o detalhe (spec 2026-12-22, secao 12). Sem login (seeder,
 * comando): ninguem, e sem limite.
 */
final class QuemVende
{
    public static function id(): ?int
    {
        $id = auth()->id();

        return $id === null ? null : (int) $id;
    }

    public static function pessoa(): ?Usuario
    {
        $usuario = auth()->user();

        return $usuario instanceof Usuario ? $usuario : null;
    }

    /** `null` = sem limite (Admin de sistema, ou ninguem logado). */
    public static function limite(): ?float
    {
        return self::pessoa()?->limiteDeDesconto();
    }
}
