<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Builders;

use App\Modules\Auditoria\Exceptions\AtividadeImutavelException;
use App\Modules\Auditoria\Models\Atividade;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builder da trilha de auditoria: recusa todo atalho de escrita em massa que vira um UPDATE
 * (update, increment/decrement e os "Each", touch, upsert, updateOrInsert, updateFrom) — ele
 * passaria por cima dos eventos e do `performUpdate` do model. Os que o Eloquent nao declara
 * (os "Each", updateOrInsert, updateFrom) iriam direto ao query builder pelo `__call`; por
 * isso estao declarados aqui. O delete em massa continua liberado — e como a poda por
 * retencao (`activitylog:clean`) apaga. `toBase()`/`DB::table` ficam fora do alcance do model.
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

    /** @param array<int, string>|string|null $column */
    public function touch($column = null): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        throw AtividadeImutavelException::alteracao();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): bool
    {
        throw AtividadeImutavelException::alteracao();
    }

    /** @param array<string, mixed> $values */
    public function updateFrom(array $values): int
    {
        throw AtividadeImutavelException::alteracao();
    }
}
