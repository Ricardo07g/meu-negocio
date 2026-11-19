<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

/**
 * Categoria de uma atividade da trilha = o `log_name` dela. So estas tres existem na
 * auditoria; o `default` do Spatie nao e uma categoria (registro manual sem nome de log).
 */
enum CategoriaAuditoria: string
{
    /** Criou/alterou/excluiu (trait RegistraAtividade + diffs manuais). */
    case Alteracoes = 'alteracoes';

    /** Entrada, saida, tentativas e 2FA. */
    case Acessos = 'acessos';

    /** Exportacoes e downloads de arquivos. */
    case Exportacoes = 'exportacoes';

    public function label(): string
    {
        return match ($this) {
            self::Alteracoes => 'Alterações',
            self::Acessos => 'Acessos',
            self::Exportacoes => 'Exportações',
        };
    }

    /** Icone Feather (fonte CSS: `feather-nome`). */
    public function icone(): string
    {
        return match ($this) {
            self::Alteracoes => 'feather-edit-3',
            self::Acessos => 'feather-log-in',
            self::Exportacoes => 'feather-download',
        };
    }
}
