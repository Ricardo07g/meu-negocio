<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

/** Nivel da rede a partir da nota (0-100): Basica < 40 <= Boa < 70 <= Forte < 100 = Excelente. */
enum NivelDeSeguranca: string
{
    case Basica = 'basica';
    case Boa = 'boa';
    case Forte = 'forte';
    case Excelente = 'excelente';

    public static function daNota(int $nota): self
    {
        return match (true) {
            $nota >= 100 => self::Excelente,
            $nota >= 70 => self::Forte,
            $nota >= 40 => self::Boa,
            default => self::Basica,
        };
    }

    public function rotulo(): string
    {
        return match ($this) {
            self::Basica => 'Básica',
            self::Boa => 'Boa',
            self::Forte => 'Forte',
            self::Excelente => 'Excelente',
        };
    }

    /** Cor CSS com contraste de texto sobre fundo claro. */
    public function cor(): string
    {
        return match ($this) {
            self::Basica => '#b42318',
            self::Boa => '#a15c07',
            self::Forte, self::Excelente => '#0f6b37',
        };
    }
}
