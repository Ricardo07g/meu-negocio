<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * O codigo do app foi recusado ao mudar uma configuracao: um 422 de `codigo` que tambem diz
 * quantas tentativas ainda cabem antes de a conta ser bloqueada (spec 7.2). `null` quando a
 * recusa nao contou (codigo ja usado): a janela nao fala em tentativas.
 */
class CodigoRecusadoNasConfiguracoes extends ValidationException
{
    public ?int $restantes = null;

    public static function comRestantes(string $mensagem, ?int $restantes): self
    {
        $excecao = self::withMessages(['codigo' => $mensagem]);
        $excecao->restantes = $restantes;

        return $excecao;
    }
}
