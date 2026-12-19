<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\CamposForaDaTrilha;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Registra criar/alterar/excluir do model na trilha de auditoria (log `alteracoes`).
 *
 * Nunca vai para a trilha o que esta em CamposForaDaTrilha::SEMPRE (carimbos, segredos e
 * estado tecnico de login — a mesma lista que o Narrador nunca exibe). Cada model acrescenta o
 * que e ruido ou derivado em `protected array $atividadeIgnorar`. O dado pessoal de
 * CamposForaDaTrilha::MASCARAR entra so como fato: o valor vira o marcador VALOR_OCULTO.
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

    /**
     * Mascara o dado pessoal antes de gravar: o campo continua na linha (a alteracao dele e
     * um fato), o valor nao. Chamado pelo ActivityLogger para toda atividade cujo registro
     * afetado e este model; registros manuais nao tem `attributes`/`old` e passam intactos.
     */
    public function tapActivity(Activity $atividade, string $evento): void
    {
        $propriedades = $atividade->properties instanceof Collection ? $atividade->properties : new Collection;

        foreach (['attributes', 'old'] as $estado) {
            $valores = $propriedades->get($estado);

            if (! is_array($valores)) {
                continue;
            }

            foreach (CamposForaDaTrilha::MASCARAR as $campo) {
                if (isset($valores[$campo]) && $valores[$campo] !== '') {
                    $valores[$campo] = CamposForaDaTrilha::VALOR_OCULTO;
                }
            }

            $propriedades = $propriedades->put($estado, $valores);
        }

        $atividade->properties = $propriedades;
    }
}
