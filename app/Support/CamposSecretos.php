<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Campos de segredo que nunca voltam no `withInput()`: a sessao fica no banco e nenhum desses
 * campos usa `old()`. Uma lista so para o `dontFlash` da validacao (`bootstrap/app.php`) e para o
 * `TratamentoErros`. `valor` e `codigo` ficam de fora de proposito: sao o dinheiro dos pagamentos e
 * o SKU do produto (e o TOTP do 2FA vale 30 s e nao se reusa).
 */
final class CamposSecretos
{
    /** @var list<string> */
    public const CAMPOS = ['password', 'password_confirmation', 'senha_atual', 'senha_2fa', 'codigo_2fa', 'codigo_recuperacao'];
}
