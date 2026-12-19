<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Eventos;

use Ricardo07g\GuardaBot\Contexto;

/**
 * Uma requisicao foi recusada pelo GuardaBot.
 */
final readonly class RequisicaoRecusada
{
    /**
     * @param  array<string, int>  $motivos
     */
    public function __construct(
        public array $motivos,
        public Contexto $contexto,
    ) {}
}
