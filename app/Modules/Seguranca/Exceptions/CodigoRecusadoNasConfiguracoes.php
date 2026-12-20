<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * O codigo do app foi recusado ao mudar uma configuracao: um 422 de `codigo` que tambem diz
 * quantas tentativas ainda cabem antes de a conta ser bloqueada (spec 7.2).
 */
class CodigoRecusadoNasConfiguracoes extends ValidationException
{
    public int $restantes = 0;

    public static function comRestantes(string $mensagem, int $restantes): self
    {
        $excecao = self::withMessages(['codigo' => $mensagem]);
        $excecao->restantes = $restantes;

        return $excecao;
    }
}
