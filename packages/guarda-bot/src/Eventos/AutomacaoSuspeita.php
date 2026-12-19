<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Eventos;

use Ricardo07g\GuardaBot\{Contexto, NivelDeRisco};

/**
 * A sessao subiu de nivel de risco. `motivos` e a janela inteira (motivo => peso).
 * `observacao` indica que o modo e observar: a aplicacao nao deve agir.
 */
final readonly class AutomacaoSuspeita
{
    /**
     * @param  array<string, int>  $motivos
     */
    public function __construct(
        public NivelDeRisco $nivel,
        public array $motivos,
        public Contexto $contexto,
        public bool $observacao,
    ) {}
}
