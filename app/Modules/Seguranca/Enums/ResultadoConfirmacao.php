<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

enum ResultadoConfirmacao: string
{
    case Confirmada = 'confirmada';
    case Recusada = 'recusada';
    case Estourada = 'estourada';
    /** Limite ja esgotado antes desta tentativa: nada e conferido nem contado. */
    case Aguardar = 'aguardar';
}
