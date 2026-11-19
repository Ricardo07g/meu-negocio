<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Services;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use App\Support\DiaLocal;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Leitura da trilha de auditoria para o relatorio diario do dono da rede.
 *
 * A rede e SEMPRE filtrada explicitamente: o escopo de leitura do model so restringe quando
 * ha usuario logado (no console, na fila e no cron ele nao filtra nada). O dia e o do fuso
 * da auditoria, convertido para um intervalo UTC — nunca `whereDate`, que cortaria o dia as
 * 21h de Brasilia.
 */
class AuditoriaService
{
    public const POR_PAGINA = 50;

    /**
     * Atividades do dia, mais recentes primeiro, paginadas por cursor.
     *
     * @return CursorPaginator<int, Atividade>
     */
    public function doDia(Rede|int $rede, string $dia, FiltrosAuditoria $filtros, ?string $cursor = null): CursorPaginator
    {
        return $this->consultaDoDia($rede, $dia, $filtros)
            ->with('causer')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::POR_PAGINA, ['*'], 'cursor', $cursor);
    }

    /** @return Builder<Atividade> */
    private function consultaDoDia(Rede|int $rede, string $dia, FiltrosAuditoria $filtros): Builder
    {
        [$inicio, $fim] = DiaLocal::intervaloUtc($dia, (string) config('auditoria.fuso'));

        return Atividade::query()
            ->where('rede_id', $this->redeId($rede))
            ->where('created_at', '>=', $inicio)
            ->where('created_at', '<', $fim)
            ->when($filtros->pessoa, fn (Builder $q, int $pessoa) => $q
                ->where('causer_type', (new Usuario)->getMorphClass())
                ->where('causer_id', $pessoa))
            ->when($filtros->unidade, fn (Builder $q, int $unidade) => $q->where('empresa_id', $unidade))
            ->when($filtros->categoria, fn (Builder $q, CategoriaAuditoria $categoria) => $q->where('log_name', $categoria->value))
            ->when($filtros->modulo, fn (Builder $q, ModuloAuditoria $modulo) => $q->whereIn('subject_type', $modulo->tiposDeRegistro()));
    }

    private function redeId(Rede|int $rede): int
    {
        return $rede instanceof Rede ? (int) $rede->getKey() : $rede;
    }
}
