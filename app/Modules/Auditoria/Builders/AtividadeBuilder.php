<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Builders;

use App\Modules\Auditoria\Exceptions\AtividadeImutavelException;
use App\Modules\Auditoria\Models\Atividade;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builder da trilha de auditoria: recusa escrita em massa (update/increment/decrement/upsert),
 * que passaria por cima dos eventos e do `performUpdate` do model. O delete em massa continua
 * liberado — e como a poda por retencao (`activitylog:clean`) apaga.
 *
 * @extends Builder<Atividade>
 */
class AtividadeBuilder extends Builder
{
    /** @param array<string, mixed> $values */
    public function update(array $values): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /** @param array<string, mixed> $extra */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /** @param array<string, mixed> $extra */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        throw AtividadeImutavelException::alteracao();
    }
}
