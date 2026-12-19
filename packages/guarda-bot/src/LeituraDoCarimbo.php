<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

/**
 * O que um carimbo decifrado diz: quando foi emitido, se pertence a sessao de
 * quem o enviou e se ja passou da validade.
 */
final readonly class LeituraDoCarimbo
{
    public function __construct(
        public int $emitidoEmMs,
        public bool $daMesmaSessao,
        public bool $vencido,
    ) {}
}
