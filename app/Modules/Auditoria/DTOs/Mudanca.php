<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

/**
 * Um campo que mudou numa atividade, ja pronto para ler: rotulo do campo (nunca a coluna
 * crua) e os valores formatados (dinheiro, data, enum, nome da referencia). Null = vazio
 * (na criacao nao ha "antes"; na exclusao nao ha "depois").
 */
final readonly class Mudanca
{
    public function __construct(
        public string $campo,
        public ?string $antes,
        public ?string $depois,
    ) {}
}
