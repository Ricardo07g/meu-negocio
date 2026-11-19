<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\CamposForaDaTrilha;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Registra criar/alterar/excluir do model na trilha de auditoria (log `alteracoes`).
 *
 * Nunca vai para a trilha o que esta em CamposForaDaTrilha::SEMPRE (carimbos, segredos e
 * estado tecnico de login — a mesma lista que o Narrador nunca exibe). Cada model acrescenta o
 * que e ruido ou derivado em `protected array $atividadeIgnorar`.
 */
trait RegistraAtividade
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        $extras = property_exists($this, 'atividadeIgnorar') ? $this->atividadeIgnorar : [];

        return LogOptions::defaults()
            ->useLogName('alteracoes')
            ->logAll()
            ->logExcept([...CamposForaDaTrilha::SEMPRE, ...$extras])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
