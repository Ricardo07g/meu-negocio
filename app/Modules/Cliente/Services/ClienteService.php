<?php

declare(strict_types=1);

namespace App\Modules\Cliente\Services;

use App\Enums\StatusParcela;
use App\Modules\Cliente\Actions\{AtualizarClienteAction, CriarClienteAction};
use App\Modules\Cliente\DTOs\ClienteData;
use App\Modules\Cliente\Models\Cliente;
use App\Support\{Busca, Relogio};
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
                ->whereMonth('data_nascimento', Relogio::agora()->month);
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
        // Dia do calendario local: a parcela que vence hoje nao vira "vencida" as 21h.
        $hoje = Relogio::hoje();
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

        // `agendamentos.inicio` e relogio de parede (gravado como digitado, sem fuso): a borda
        // dele sai do relogio local; `created_at` e instante em UTC e fica com o `now()`.
        if ($atividade === 'ativo') {
            $desde = now()->subDays(30);
            $desdeParede = Relogio::agora()->subDays(30)->format('Y-m-d H:i:s');
            $query->where(fn ($q) => $q
                ->whereHas('agendamentos', fn ($sq) => $sq->where('inicio', '>=', $desdeParede))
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
            $desdeParede = Relogio::agora()->subDays($dias)->format('Y-m-d H:i:s');
            $query->whereDoesntHave('agendamentos', fn ($q) => $q->where('inicio', '>=', $desdeParede))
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
