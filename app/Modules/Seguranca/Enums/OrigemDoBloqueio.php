<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/**
 * Onde aconteceram os 5 erros de codigo que bloquearam a conta (spec 2026-12-20, secao 7.1).
 * O valor vai para a trilha (`properties.origem`) e para o log `seguranca`; o rotulo, para o
 * relatorio do Admin.
 */
enum OrigemDoBloqueio: string
{
    case Login = 'login';
    case Confirmacao = 'confirmacao';
    case Configuracoes = 'configuracoes';
    case TrocaDeSenha = 'troca_de_senha';

    public function rotulo(): string
    {
        return match ($this) {
            self::Login => 'Login',
            self::Confirmacao => 'Confirmação de identidade',
            self::Configuracoes => 'Configurações de segurança',
            // A troca obrigatoria e a do Meu Perfil (ADR-0038): as duas pedem a senha atual.
            self::TrocaDeSenha => 'Troca de senha',
        };
    }
}
