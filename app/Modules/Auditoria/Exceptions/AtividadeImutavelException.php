<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Exceptions;

/**
 * A trilha de auditoria e append-only: nenhum registro e alterado ou excluido pelo model.
 *
 * E erro de programacao (nao ha tela nem rota que faca isso), por isso LogicException e nao
 * NegocioException: deve aparecer no log com stack trace. So a poda por retencao apaga
 * (`activitylog:clean`, delete em massa sem eventos).
 */
class AtividadeImutavelException extends \LogicException
{
    public static function alteracao(): self
    {
        return new self('A trilha de auditoria não pode ser alterada.');
    }

    public static function exclusao(): self
    {
        return new self('A trilha de auditoria não pode ser excluída — só a poda por retenção remove registros.');
    }
}
