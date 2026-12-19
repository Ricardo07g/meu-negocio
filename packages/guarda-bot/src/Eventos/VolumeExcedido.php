<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Eventos;

use Ricardo07g\GuardaBot\{Contexto, NivelDeRisco};

/**
 * Um balde de volume passou do limite: `contagem` acessos em `janela` segundos,
 * acima de `limite`.
 */
final readonly class VolumeExcedido
{
    public function __construct(
        public string $balde,
        public int $contagem,
        public int $limite,
        public int $janela,
        public NivelDeRisco $nivel,
        public Contexto $contexto,
        public bool $observacao,
    ) {}
}
