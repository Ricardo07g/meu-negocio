<?php

declare(strict_types=1);

namespace App\Modules\Venda\Requests\Concerns;

/**
 * O navegador conta a quebra de linha como 1 caractere (e o `maxlength` do campo tambem), mas a envia
 * como 2 (CRLF): sem isto, um motivo que coube na caixa seria recusado por tamanho.
 */
trait NormalizaMotivo
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('motivo'))) {
            $this->merge(['motivo' => str_replace(["\r\n", "\r"], "\n", $this->input('motivo'))]);
        }
    }
}
