<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Eventos;

/** Disparado quando as tentativas de confirmar a identidade se esgotam. */
final readonly class ConfirmacaoDeIdentidadeEstourada
{
    public function __construct(
        public int $usuarioId,
        public int $redeId,
    ) {}
}
