<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Como a rede aceita a confirmacao nas partes marcadas (ADR-0038). */
enum MetodoDeConfirmacao: string
{
    /** Quem tem 2FA confirma com o codigo; quem nao tem, com a senha. */
    case SenhaOuCodigo = 'senha_ou_codigo';

    /** So o codigo do app (ou de recuperacao): quem nao tem 2FA nao faz a acao ate configurar. */
    case SoCodigo = 'so_codigo';

    public function rotulo(): string
    {
        return match ($this) {
            self::SenhaOuCodigo => 'Senha ou código do app',
            self::SoCodigo => 'Só o código do app',
        };
    }
}
