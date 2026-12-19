<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Eventos;

use Ricardo07g\GuardaBot\{Contexto, NivelDeRisco};

/**
 * A aplicacao deve exigir nova verificacao (ex.: desafio) para esta sessao.
 */
final readonly class VerificacaoExigida
{
    public function __construct(
        public NivelDeRisco $nivel,
        public Contexto $contexto,
    ) {}
}
