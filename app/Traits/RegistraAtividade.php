<?php

declare(strict_types=1);

namespace App\Traits;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Registra criar/alterar/excluir do model na trilha de auditoria (log `alteracoes`).
 *
 * Nunca vai para a trilha: carimbos de tempo, segredos e estado tecnico de login (nomes EXATOS —
 * o `logExcept` do Spatie compara por igualdade, nao aceita curinga). Cada model acrescenta o
 * que e ruido ou derivado em `protected array $atividadeIgnorar`.
 */
trait RegistraAtividade
{
    use LogsActivity;

    /** @var list<string> */
    private const ATIVIDADE_NUNCA_REGISTRAR = [
        'created_at',
        'updated_at',
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_ultimo_passo',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        $extras = property_exists($this, 'atividadeIgnorar') ? $this->atividadeIgnorar : [];

        return LogOptions::defaults()
            ->useLogName('alteracoes')
            ->logAll()
            ->logExcept([...self::ATIVIDADE_NUNCA_REGISTRAR, ...$extras])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
