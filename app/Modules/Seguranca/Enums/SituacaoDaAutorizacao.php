<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Situacao de uma autorizacao de computador (ADR-0037). "Vencida" nao e situacao: e aprovada com o prazo no passado. */
enum SituacaoDaAutorizacao: string
{
    case Pendente = 'pendente';
    case Aprovada = 'aprovada';
    case Recusada = 'recusada';
    case Encerrada = 'encerrada';

    public function rotulo(): string
    {
        return match ($this) {
            self::Pendente => 'Esperando aprovação',
            self::Aprovada => 'Autorizado',
            self::Recusada => 'Recusado',
            self::Encerrada => 'Encerrado',
        };
    }
}
