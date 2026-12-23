<?php

declare(strict_types=1);

namespace App\Modules\Dashboard\Services;

use App\Enums\{StatusAgendamento, StatusCaixa, StatusParcela};
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Models\{BaixaDespesa, BaixaPagamento, Caixa};
use App\Modules\Conta\Models\Conta;
use App\Modules\Dashboard\Support\BlocosDoPainel;
use App\Modules\Pagamento\Models\ParcelaPagamento;
use App\Modules\Tenant\Models\Empresa;
use App\Support\{ContextoEmpresa, Relogio};
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\{Builder, Collection};
use Illuminate\Support\Facades\DB;

class DashboardService
{
    /**
     * Indicadores do painel, so dos blocos que a pessoa pode ver (`BlocosDoPainel`). O bloco fora
     * do perfil nem e consultado: alem de poupar as agregacoes, o numero nao chega a view.
     */
    public function indicadores(BlocosDoPainel $blocos): array
    {
        $dados = ['blocos' => $blocos];

        if ($blocos->agenda) {
            $dados['agendamentosHoje'] = $this->agendamentosHoje();
            $dados['aindaPorVir'] = $this->agendamentosAindaPorVir();
            $dados['agendaDeHoje'] = $this->agendaDeHoje();
            $dados['agendamentosPorStatusMes'] = $this->agendamentosPorStatusMes();
        }

        if ($blocos->resultado) {
            $dados['receitaMes'] = $this->receitaMes();
            $dados['receitaMesAnterior'] = $this->receitaMesAnterior();
            $dados['despesaMes'] = $this->despesaMes();
            $dados['despesaMesAnterior'] = $this->despesaMesAnterior();
            $dados['fluxoUltimos6Meses'] = $this->fluxoUltimos6Meses();
        }

        if ($blocos->caixa) {
            $dados['caixasAbertos'] = $this->caixasAbertosHoje();
            $dados['unidadesNoFiltro'] = $this->unidadesNoFiltro();
        }

        if ($blocos->aReceber) {
            $dados['contasReceber'] = $this->contasReceberQuantidade();
            $dados['totalContasReceber'] = $this->contasReceberTotal();
            $dados['parcelasVencendo'] = $this->parcelasVencendo();
        }

        if ($blocos->contas) {
            $dados['saldoPorConta'] = $this->saldoPorConta();
        }

        return $dados;
    }

    /**
     * Contas ativas da empresa (gaveta primeiro). So a gaveta (Caixa) tem saldo
     * controlado; banco/carteira sao rotulos de origem (ADR-0011) — a view mostra
     * o saldo so da gaveta. Com varias unidades no filtro, a view mostra de qual
     * unidade e cada conta (senao seriam tres "Caixa" iguais).
     *
     * @return Collection<int, Conta>
     */
    public function saldoPorConta(): Collection
    {
        return Conta::ativas()
            ->with('empresa:id,nome')
            ->orderBy('empresa_id')
            ->orderByDesc('eh_caixa_padrao')
            ->orderBy('nome')
            ->get();
    }

    public function agendamentosHoje(): int
    {
        // `inicio` e relogio de parede (gravado como digitado): compara com o dia local.
        return Agendamento::whereDate('inicio', Relogio::hoje())->count();
    }

    /**
     * Receita do mes: o que o cliente efetivamente pagou, liquido.
     *
     * Baixa estornada NAO conta — venda cancelada nao e faturamento. Mesma regra
     * de `Pagamento::totalRecebidoLiquido()`, do `ResumoDiaService` e do extrato
     * da conta; sem ela o dashboard anunciava receita de uma venda desfeita
     * enquanto o caixa do mesmo dia mostrava resultado zero.
     */
    public function receitaMes(): float
    {
        return $this->somaLiquida(
            $this->noMes(BaixaPagamento::whereNull('estornado_em'))
        );
    }

    public function receitaMesAnterior(): float
    {
        return $this->somaLiquida(
            $this->noMes(BaixaPagamento::whereNull('estornado_em'), Relogio::agora()->subMonthNoOverflow())
        );
    }

    /**
     * Despesa nao tem estorno: `BaixaDespesa` usa SoftDeletes, e o global scope
     * ja tira as apagadas.
     */
    public function despesaMes(): float
    {
        return $this->somaLiquida(
            $this->noMes(BaixaDespesa::query())
        );
    }

    public function despesaMesAnterior(): float
    {
        return $this->somaLiquida(
            $this->noMes(BaixaDespesa::query(), Relogio::agora()->subMonthNoOverflow())
        );
    }

    /**
     * Restringe as baixas ao mes LOCAL (o atual, ou o do instante informado). A data da baixa e
     * um instante em UTC: `whereMonth` cortaria o mes as 21h de Brasilia do ultimo dia, e a
     * venda da noite de 31/12 entraria em janeiro.
     *
     * @template TModel of BaixaPagamento|BaixaDespesa
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function noMes(Builder $query, ?CarbonInterface $referencia = null): Builder
    {
        [$inicio, $fim] = Relogio::mesEmUtc($referencia);

        return $query->where('data', '>=', $inicio)->where('data', '<', $fim);
    }

    /**
     * Soma o valor LIQUIDO das baixas da query: principal + multa + juros −
     * desconto, a mesma conta de `BaixaPagamento::valorTotal()`. Somar so
     * `valor` fazia o dashboard divergir do caixa e do extrato em toda parcela
     * recebida com juros, multa ou desconto.
     *
     * @param  Builder<BaixaPagamento>|Builder<BaixaDespesa>  $query
     */
    private function somaLiquida(Builder $query): float
    {
        return round((float) $query->sum(DB::raw('valor + multa + juros - desconto')), 2);
    }

    public function contasReceberQuantidade(): int
    {
        return ParcelaPagamento::where('status', StatusParcela::Pendente)->count();
    }

    public function contasReceberTotal(): float
    {
        return (float) ParcelaPagamento::where('status', StatusParcela::Pendente)
            ->selectRaw('SUM(valor - valor_pago) as total')
            ->value('total') ?? 0;
    }

    /**
     * Caixas abertos HOJE nas empresas em contexto (EmpresaTrait) — evita exibir um caixa de dia
     * anterior deixado em aberto. Um por empresa; com "Todas as empresas" no filtro podem ser
     * varios, e o card soma o que ha nas gavetas.
     *
     * @return Collection<int, Caixa>
     */
    public function caixasAbertosHoje(): Collection
    {
        return Caixa::with('empresa:id,nome')
            ->where('status', StatusCaixa::Aberto)
            ->whereDate('data', Relogio::hoje())
            ->orderBy('empresa_id')
            ->get();
    }

    /**
     * Quantas unidades o aviso do caixa considera: uma com unidade escolhida, senao as do filtro
     * cuja licenca tem o financeiro — a do Gratis nao abre caixa e deixaria o aviso amarelo para
     * sempre. Com "Todas" e so parte delas aberta, o aviso diz "N de M caixas abertos".
     */
    public function unidadesNoFiltro(): int
    {
        if (ContextoEmpresa::resolver() !== null) {
            return 1;
        }

        $selecionadas = array_map('intval', (array) session('empresas_atuais', []));

        return max(1, Empresa::whereIn('id', $selecionadas)
            ->whereHas('plano', fn (Builder $plano) => $plano->where('tem_financeiro', true))
            ->count());
    }

    /**
     * Os de hoje que ainda estao por vir: horario a partir de agora (relogio de parede do negocio),
     * so Agendado ou Confirmado — o cancelado nao vem e o finalizado ja foi atendido.
     */
    public function agendamentosAindaPorVir(): int
    {
        return Agendamento::whereIn('status', [StatusAgendamento::Agendado, StatusAgendamento::Confirmado])
            ->where('inicio', '>=', Relogio::parede())
            ->where('inicio', '<', Relogio::agora()->addDay()->startOfDay()->format('Y-m-d H:i:s'))
            ->count();
    }

    /**
     * A agenda do dia inteiro do negocio (o prototipo mostra tambem quem ja esta em atendimento),
     * em ordem de horario e sem os cancelados, ate `$limite` linhas. `total` diz quantos ha, para a
     * lista terminar em "e mais N na agenda".
     *
     * Respeita o EmpresaTrait (as unidades do filtro).
     *
     * @return array{itens: Collection<int, Agendamento>, total: int}
     */
    public function agendaDeHoje(int $limite = 8): array
    {
        $doDia = fn () => Agendamento::whereDate('inicio', Relogio::hoje())
            ->where('status', '!=', StatusAgendamento::Cancelado);

        return [
            'itens' => $doDia()
                ->with(['cliente:id,nome', 'servico:id,nome', 'atendente:id,nome'])
                ->orderBy('inicio')
                ->orderBy('id')
                ->limit($limite)
                ->get(),
            'total' => $doDia()->count(),
        ];
    }

    /**
     * Parcelas a receber vencendo nos proximos N dias (incluindo
     * hoje), em status Pendente ou ParcialmentePago. Limitado a 5.
     *
     * Decisao: focar so em "a receber" (Pagamento) por simplicidade
     * visual. Despesa fica de fora desta lista — a contraparte de
     * "alertas a pagar" e um futuro card proprio se necessario.
     *
     * Respeita EmpresaTrait via ParcelaPagamento.
     */
    public function parcelasVencendo(int $dias = 7, int $limite = 5): Collection
    {
        return ParcelaPagamento::with(['pagamento:id,cliente_id', 'pagamento.cliente:id,nome'])
            ->whereIn('status', [StatusParcela::Pendente, StatusParcela::Vencido])
            ->whereBetween('data_vencimento', [Relogio::hoje(), Relogio::agora()->addDays($dias)->toDateString()])
            ->orderBy('data_vencimento')
            ->limit($limite)
            ->get();
    }

    /**
     * Receita (BaixaPagamento) e Despesa (BaixaDespesa) somadas por mes
     * nos ultimos 6 meses (do mais antigo ao mes atual). Usado pelo
     * grafico de fluxo financeiro.
     *
     * Mesma conta dos cards do topo (`somaLiquida`): liquido e sem estorno —
     * senao a curva contradiz o numero exibido logo acima dela.
     *
     * Respeita EmpresaTrait nos dois modelos.
     */
    public function fluxoUltimos6Meses(): array
    {
        $meses = collect();
        // Primeiro o dia 1, depois volta: subMonths no dia 31 transbordaria (31/07 - 5 meses
        // = 03/03, e fevereiro sumia do grafico).
        // Meses do calendario LOCAL.
        $cursor = Relogio::agora()->startOfMonth()->subMonths(5);
        $fim = Relogio::agora()->startOfMonth();

        while ($cursor->lte($fim)) {
            $receita = $this->somaLiquida($this->noMes(BaixaPagamento::whereNull('estornado_em'), $cursor));
            $despesa = $this->somaLiquida($this->noMes(BaixaDespesa::query(), $cursor));

            $meses->push([
                'label' => ucfirst($cursor->locale('pt_BR')->isoFormat('MMM/YY')),
                'receita' => $receita,
                'despesa' => $despesa,
            ]);

            $cursor = $cursor->addMonth();
        }

        return $meses->values()->all();
    }

    /**
     * Distribuicao dos agendamentos do mes vigente por status.
     * Usado pelo grafico donut.
     */
    public function agendamentosPorStatusMes(): array
    {
        $mes = Relogio::agora();
        $contagem = Agendamento::whereYear('inicio', $mes->year)
            ->whereMonth('inicio', $mes->month)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return collect(StatusAgendamento::cases())
            ->map(fn (StatusAgendamento $s) => [
                'status' => $s->value,
                'label' => $s->label(),
                'cor' => $s->cor(),
                'total' => (int) ($contagem[$s->value] ?? 0),
            ])
            ->all();
    }
}
