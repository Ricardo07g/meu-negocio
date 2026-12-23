<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/**
 * As partes do sistema em que a rede escolhe pedir "Confirme que e voce" (ADR-0038). Cada uma e uma
 * coluna booleana em `redes`. Contas de Admin = qualquer acao cujo alvo e (ou passa a ser) Admin.
 */
enum ParteDaConfirmacao: string
{
    case Exportacoes = 'exportacoes';
    case ContasDeAdmin = 'contas_admin';
    case GestaoDeUsuarios = 'usuarios';
    case PerfisDeAcesso = 'perfis';
    case AprovacaoDeDesconto = 'descontos';

    public function rotulo(): string
    {
        return match ($this) {
            self::Exportacoes => 'Exportações',
            self::ContasDeAdmin => 'Contas de Admin',
            self::GestaoDeUsuarios => 'Gestão de usuários',
            self::PerfisDeAcesso => 'Perfis de acesso',
            self::AprovacaoDeDesconto => 'Aprovação de desconto',
        };
    }

    public function coluna(): string
    {
        return 'confirmacao_'.$this->value;
    }
}
