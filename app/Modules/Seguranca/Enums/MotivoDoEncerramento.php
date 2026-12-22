<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Por que uma autorizacao (ou um pedido) de computador deixou de valer (ADR-0037). */
enum MotivoDoEncerramento: string
{
    case Revogada = 'revogada';
    case PrazoAlterado = 'prazo_alterado';
    case Substituida = 'substituida';
    case Vencida = 'vencida';
    case ItemDesligado = 'item_desligado';

    public function rotulo(): string
    {
        return match ($this) {
            self::Revogada => 'Revogado pelo Admin',
            self::PrazoAlterado => 'Cancelado pela mudança de prazo',
            self::Substituida => 'Substituído por um pedido novo',
            self::Vencida => 'Venceu o prazo',
            self::ItemDesligado => 'Encerrado ao desligar a exigência',
        };
    }
}
