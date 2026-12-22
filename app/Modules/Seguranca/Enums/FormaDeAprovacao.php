<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Como a autorizacao de computador foi aprovada (ADR-0035). */
enum FormaDeAprovacao: string
{
    /** Um Admin aprovou o pedido de uma pessoa da equipe (tela Computadores ou sino). */
    case Admin = 'admin';

    /** O proprio Admin aprovou pelo link de uso unico do e-mail. */
    case Email = 'email';

    /** O Admin ligou o item ou mudou o prazo neste navegador (acabou de digitar o codigo do app). */
    case AoConfigurar = 'ao_configurar';

    public function rotulo(): string
    {
        return match ($this) {
            self::Admin => 'pelo Admin',
            self::Email => 'pelo e-mail',
            self::AoConfigurar => 'ao ligar',
        };
    }
}
