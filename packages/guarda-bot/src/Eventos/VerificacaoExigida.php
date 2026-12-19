<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Eventos;

use Ricardo07g\GuardaBot\{Contexto, NivelDeRisco};

/**
 * A aplicacao pediu nova verificacao (ex.: desafio) para esta sessao.
 *
 * `origem` diz quem pediu: `'volume'` (`guarda-bot.volume`) ou `'sessao'`
 * (`guarda-bot.sessao`). `motivos` (motivo => peso) sao os da requisicao que
 * disparou o pedido; no volume, `['volume_suave' => peso]`.
 */
final readonly class VerificacaoExigida
{
    /**
     * @param  'volume'|'sessao'  $origem
     * @param  array<string, int>  $motivos
     */
    public function __construct(
        public NivelDeRisco $nivel,
        public Contexto $contexto,
        public string $origem,
        public array $motivos,
    ) {}
}
