<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

/**
 * Nivel de risco de uma sessao, resumido dos motivos recentes.
 */
enum NivelDeRisco: string
{
    case Baixo = 'baixo';
    case Medio = 'medio';
    case Alto = 'alto';

    public function acimaDe(self $outro): bool
    {
        return $this->ordem() > $outro->ordem();
    }

    private function ordem(): int
    {
        return match ($this) {
            self::Baixo => 0,
            self::Medio => 1,
            self::Alto => 2,
        };
    }
}
