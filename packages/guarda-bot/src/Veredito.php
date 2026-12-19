<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

/**
 * Resultado da avaliacao de uma requisicao: score de 0 a 100 e os motivos
 * (motivo => peso aplicado) que o compuseram.
 */
final readonly class Veredito
{
    /**
     * Score como se toda capacidade estivesse em `ativo`: soma (teto 100) do peso
     * configurado de cada motivo, inclusive os que `observar` zerou. Mostra, ainda
     * em `observar`, o que o `ativo` bloquearia.
     */
    public int $scoreSeAtivo;

    /**
     * @param  array<string, int>  $motivos
     * @param  int|null  $scoreSeAtivo  null = igual ao `score` (veredito montado a mao)
     */
    public function __construct(
        public int $score,
        public array $motivos,
        public int $limiar,
        ?int $scoreSeAtivo = null,
    ) {
        $this->scoreSeAtivo = $scoreSeAtivo ?? $score;
    }

    public function deveBloquear(): bool
    {
        return $this->score >= $this->limiar;
    }

    public function limpo(): bool
    {
        return $this->motivos === [];
    }
}
