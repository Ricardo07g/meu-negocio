<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Quando o pedido de troca de senha do Admin passa a barrar a equipe (spec 8.5). */
enum QuandoTrocarSenha: string
{
    /** No proximo clique de cada pessoa. */
    case Agora = 'agora';

    /** Da meia-noite de amanha (fuso da auditoria) em diante: hoje ninguem e interrompido. */
    case Amanha = 'amanha';

    public function rotulo(): string
    {
        return match ($this) {
            self::Agora => 'Agora',
            self::Amanha => 'Amanhã',
        };
    }
}
