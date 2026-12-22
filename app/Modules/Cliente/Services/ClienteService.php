<?php

declare(strict_types=1);

namespace App\Modules\Cliente\Services;

use App\Enums\StatusParcela;
use App\Modules\Cliente\Actions\{AtualizarClienteAction, CriarClienteAction};
use App\Modules\Cliente\DTOs\ClienteData;
use App\Modules\Cliente\Models\Cliente;
use App\Support\Busca;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ClienteService
{
    public function __construct(
        private CriarClienteAction $criarCliente,
        private AtualizarClienteAction $atualizarCliente,
    ) {}

    public function listar(array $filtros = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = Cliente::query()->with('arquivoPrincipal')->orderBy('nome');

        if (! empty($filtros['q'])) {
            $q = $filtros['q'];
            $query->where(function ($sub) use ($q) {
                $sub->whereLike('nome', Busca::termo($q))
                    ->orWhereLike('telefone', Busca::termo($q))
                    ->orWhereLike('email', Busca::termo($q))
                    ->orWhereLike('cpf', Busca::termo($q))
                    ->orWhereLike('cidade', Busca::termo($q));
            });
        }

        $this->aplicarSituacaoFinanceira($query, $filtros['situacao_financeira'] ?? null);
        $this->aplicarAtividade($query, $filtros['atividade'] ?? null);

        if (! empty($filtros['aniversariantes'])) {
            $query->whereNotNull('data_nascimento')
                ->whereMonth('data_nascimento', now()->month);
        }

        if (! empty($filtros['com_whatsapp'])) {
            $query->where('telefone_whatsapp', true);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * O vencimento mora na PARCELA, nao no titulo (`pagamentos` nao tem `data_vencimento`):
     * "em aberto" = parcela Pendente (ou Vencido gravado); "vencida" = em aberto com vencimento
     * no passado. Parcela cancelada (estorno) ou renegociada nao conta.
     */
    private function aplicarSituacaoFinanceira($query, ?string $situacao): void
    {
        $hoje = now()->toDateString();
        $emAberto = fn ($q) => $q->whereIn('status', [StatusParcela::Pendente, StatusParcela::Vencido]);
        $vencida = fn ($q) => $emAberto($q)->whereDate('data_vencimento', '<', $hoje);

        match ($situacao) {
            'em_dia' => $query->whereDoesntHave('pagamentos.parcelas', $vencida),
            'pendente' => $query->whereHas('pagamentos.parcelas', $emAberto)
                ->whereDoesntHave('pagamentos.parcelas', $vencida),
            'vencido' => $query->whereHas('pagamentos.parcelas', $vencida),
            default => null,
        };
    }

    private function aplicarAtividade($query, ?string $atividade): void
    {
        if (! $atividade || $atividade === 'todos') {
            return;
        }

        if ($atividade === 'novo') {
            $query->where('created_at', '>=', now()->subDays(30));

            return;
        }

        if ($atividade === 'ativo') {
            $desde = now()->subDays(30);
            $query->where(fn ($q) => $q
                ->whereHas('agendamentos', fn ($sq) => $sq->where('inicio', '>=', $desde))
                ->orWhereHas('vendasEtapas', fn ($sq) => $sq->where('created_at', '>=', $desde))
                ->orWhereHas('vendasProduto', fn ($sq) => $sq->where('created_at', '>=', $desde))
            );

            return;
        }

        // sumido_30, sumido_60, sumido_90, sumido_180
        if (str_starts_with($atividade, 'sumido_')) {
            $dias = (int) substr($atividade, 7);
            if ($dias <= 0) {
                return;
            }
            $desde = now()->subDays($dias);
            $query->whereDoesntHave('agendamentos', fn ($q) => $q->where('inicio', '>=', $desde))
                ->whereDoesntHave('vendasEtapas', fn ($q) => $q->where('created_at', '>=', $desde))
                ->whereDoesntHave('vendasProduto', fn ($q) => $q->where('created_at', '>=', $desde));
        }
    }

    public function buscar(int $id): Cliente
    {
        return Cliente::findOrFail($id);
    }

    public function criar(ClienteData $data): Cliente
    {
        return $this->criarCliente->executar($data);
    }

    public function atualizar(Cliente $cliente, ClienteData $data): Cliente
    {
        return $this->atualizarCliente->executar($cliente, $data);
    }

    public function excluir(Cliente $cliente): void
    {
        $cliente->delete();
    }
}
