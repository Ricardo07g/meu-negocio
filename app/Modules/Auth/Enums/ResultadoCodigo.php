<?php

declare(strict_types=1);

namespace App\Modules\Auth\Enums;

/**
 * O que `DoisFatoresService::conferirCodigo` concluiu sobre um codigo do app autenticador.
 * `JaUsado` = codigo certo, mas de um passo de 30s ja consumido (anti-replay): quem pede o
 * codigo a cada acao precisa dizer "espere o proximo", e nao "codigo invalido".
 */
enum ResultadoCodigo
{
    case Valido;
    case Invalido;
    case JaUsado;
}
