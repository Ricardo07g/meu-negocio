<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A vida de um pedido de aprovacao de desconto (ADR-0040): pendente -> aprovado -> usado, ou uma das
 * saidas (recusado, cancelado, vencido). So `pendente` e `aprovado` estao VIVAS: contam o prazo e
 * ocupam a unica vaga de pedido do vendedor (indice unico parcial na tabela).
 */
enum SituacaoAprovacaoDesconto: string
{
    case Pendente = 'pendente';
    case Aprovado = 'aprovado';
    case Recusado = 'recusado';
    case Cancelado = 'cancelado';
    case Vencido = 'vencido';
    case Usado = 'usado';

    /** @return list<self> */
    public static function vivas(): array
    {
        return [self::Pendente, self::Aprovado];
    }

    public function viva(): bool
    {
        return in_array($this, self::vivas(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pendente => 'Esperando',
            self::Aprovado => 'Aprovado',
            self::Recusado => 'Recusado',
            self::Cancelado => 'Cancelado',
            self::Vencido => 'Venceu',
            self::Usado => 'Aprovado e vendido',
        };
    }

    public function cor(): string
    {
        return match ($this) {
            self::Pendente => 'warning',
            self::Aprovado, self::Usado => 'success',
            self::Recusado => 'danger',
            self::Cancelado, self::Vencido => 'secondary',
        };
    }
}
