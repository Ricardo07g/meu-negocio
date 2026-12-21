<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

enum ResultadoConfirmacao: string
{
    case Confirmada = 'confirmada';
    case Recusada = 'recusada';
    /**
     * Recusada, mas o codigo do app era certo e de um passo de 30 s ja usado: a tela pede para
     * esperar o proximo. Nao conta para o bloqueio nem vai para a trilha (so o log `seguranca`).
     * Acontece no modo "a cada download", com dois downloads no mesmo intervalo.
     */
    case JaUsado = 'ja_usado';
    case Estourada = 'estourada';
    /** Limite ja esgotado antes desta tentativa: nada e conferido nem contado. */
    case Aguardar = 'aguardar';
}
