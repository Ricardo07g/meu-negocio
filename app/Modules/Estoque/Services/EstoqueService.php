<?php

declare(strict_types=1);

namespace App\Modules\Estoque\Services;

use App\Enums\TipoMovimentoEstoque;
use App\Modules\Estoque\DTOs\RegistrarMovimentoData;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Produto\Models\Produto;
use App\Support\{Busca, Relogio};
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EstoqueService
{
    public function registrarMovimento(RegistrarMovimentoData $data): MovimentoEstoque
    {
        return DB::transaction(function () use ($data) {
            $produto = Produto::findOrFail($data->produto_id);

            $movimento = MovimentoEstoque::create([
                'produto_id' => $data->produto_id,
                'tipo' => $data->tipo,
                'quantidade' => $data->quantidade,
            ]);

            match ($data->tipo) {
                TipoMovimentoEstoque::Entrada => $produto->increment('quantidade', $data->quantidade),
                TipoMovimentoEstoque::Saida => $produto->decrement('quantidade', $data->quantidade),
                TipoMovimentoEstoque::Ajuste => $produto->update(['quantidade' => $data->quantidade]),
            };

            return $movimento;
        });
    }

    public function listarMovimentos(array $filtros = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = MovimentoEstoque::with('produto')->orderBy('created_at', 'desc');

        if (! empty($filtros['produto_id'])) {
            $query->where('produto_id', $filtros['produto_id']);
        }

        if (! empty($filtros['tipo'])) {
            $query->where('tipo', $filtros['tipo']);
        }

        if (! empty($filtros['q'])) {
            $q = $filtros['q'];
            $query->whereHas('produto', function ($sub) use ($q) {
                $sub->whereLike('nome', Busca::termo($q))
                    ->orWhereLike('codigo', Busca::termo($q));
            });
        }

        // `created_at` e instante em UTC; o periodo sao dias do calendario local. As bordas
        // viram meia-noite local em UTC (intervalo semiaberto) — `whereDate` cortaria o dia
        // as 21h de Brasilia.
        [$dataInicio, $dataFim] = $this->resolverPeriodo($filtros);

        if ($inicio = $this->bordaEmUtc($dataInicio, 0)) {
            $query->where('created_at', '>=', $inicio);
        }

        if ($fim = $this->bordaEmUtc($dataFim, 1)) {
            $query->where('created_at', '<', $fim);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /** @return array{0: ?string, 1: ?string} dias `Y-m-d` do calendario local */
    private function resolverPeriodo(array $filtros): array
    {
        $hoje = Relogio::agora();

        return match ($filtros['periodo_preset'] ?? null) {
            'hoje' => [$hoje->toDateString(), $hoje->toDateString()],
            '7dias' => [$hoje->subDays(6)->toDateString(), $hoje->toDateString()],
            '30dias' => [$hoje->subDays(29)->toDateString(), $hoje->toDateString()],
            'mes_atual' => [$hoje->startOfMonth()->toDateString(), $hoje->endOfMonth()->toDateString()],
            default => [$filtros['data_inicio'] ?? null, $filtros['data_fim'] ?? null],
        };
    }

    /**
     * Inicio (0) ou fim exclusivo (1) do dia local em UTC. Data vazia ou invalida nao filtra.
     *
     * @param  0|1  $borda
     */
    private function bordaEmUtc(mixed $dia, int $borda): ?CarbonImmutable
    {
        if (! is_string($dia) || $dia === '') {
            return null;
        }

        try {
            return Relogio::diaEmUtc($dia)[$borda];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
