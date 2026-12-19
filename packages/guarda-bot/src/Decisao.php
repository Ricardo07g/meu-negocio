<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

/**
 * O que o GuardaBot decidiu fazer com uma requisicao.
 */
enum Decisao: string
{
    case Permitir = 'permitir';
    case ExigirVerificacao = 'exigir_verificacao';
    case Recusar = 'recusar';
}
