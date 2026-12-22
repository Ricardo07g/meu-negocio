@extends('layouts.app')

@section('titulo', 'Início - Meu Negócio')
@section('titulo-pagina', 'Início')

@php
    /** @var \App\Modules\Dashboard\Support\BlocosDoPainel $blocos */
    $usuario = auth()->user();
    $primeiroNome = explode(' ', trim($usuario->nome ?? ''))[0] ?? '';
    $moeda = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');

    // Variacao contra o mes anterior. Sem base (mes anterior zerado), nao ha percentual honesto:
    // o card diz "sem dados do mes anterior" em vez de inventar +100%.
    $variacao = function (float $atual, float $anterior): ?float {
        if ($anterior <= 0) {
            return null;
        }

        return round((($atual - $anterior) / $anterior) * 100, 1);
    };

    // KPIs principais: cada um so existe se o bloco do perfil permitir; a grade se ajusta a quantos sobraram.
    $kpis = [];

    if ($blocos->agenda) {
        $kpis[] = [
            'rotulo' => 'Agendamentos hoje', 'valor' => (string) $agendamentosHoje, 'cor' => 'primary', 'icone' => 'feather-calendar',
            'detalhe' => ucfirst(\App\Support\Relogio::agora()->locale('pt_BR')->isoFormat('dddd')), 'detalheIcone' => 'feather-clock', 'detalheCor' => 'text-muted',
        ];
    }

    if ($blocos->resultado) {
        $deltaReceita = $variacao($receitaMes, $receitaMesAnterior);
        $deltaDespesa = $variacao($despesaMes, $despesaMesAnterior);
        $textoDelta = fn (?float $d): string => $d === null
            ? 'sem dados do mês anterior'
            : ($d >= 0 ? '+' : '').number_format($d, 1, ',', '.').'% vs. mês anterior';

        // Receita subir e bom (verde); despesa subir e ruim (vermelho).
        $kpis[] = [
            'rotulo' => 'Receita do mês', 'valor' => $moeda($receitaMes), 'cor' => 'success', 'icone' => 'feather-trending-up',
            'detalhe' => $textoDelta($deltaReceita),
            'detalheIcone' => $deltaReceita === null ? 'feather-minus' : ($deltaReceita >= 0 ? 'feather-trending-up' : 'feather-trending-down'),
            'detalheCor' => $deltaReceita === null ? 'text-muted' : ($deltaReceita >= 0 ? 'text-success' : 'text-danger'),
        ];
        $kpis[] = [
            'rotulo' => 'Despesas do mês', 'valor' => $moeda($despesaMes), 'cor' => 'danger', 'icone' => 'feather-trending-down',
            'detalhe' => $textoDelta($deltaDespesa),
            'detalheIcone' => $deltaDespesa === null ? 'feather-minus' : ($deltaDespesa >= 0 ? 'feather-trending-up' : 'feather-trending-down'),
            'detalheCor' => $deltaDespesa === null ? 'text-muted' : ($deltaDespesa <= 0 ? 'text-success' : 'text-danger'),
        ];
    }

    if ($blocos->caixa) {
        // O que ha na gaveta agora (abertura + entradas − saidas), nao so o valor de abertura.
        if ($caixasAbertos->isEmpty()) {
            $kpis[] = [
                'rotulo' => 'Caixa de hoje', 'valor' => 'Fechado', 'cor' => 'dark', 'icone' => 'feather-inbox',
                'detalhe' => 'Nenhum caixa aberto hoje', 'detalheIcone' => 'feather-lock', 'detalheCor' => 'text-muted',
            ];
        } else {
            $naGaveta = $caixasAbertos->sum(fn ($caixa) => $caixa->saldoCalculado());
            $detalheCaixa = $caixasAbertos->count() === 1
                ? 'Aberto hoje com '.$moeda((float) $caixasAbertos->first()->saldo_abertura)
                : $caixasAbertos->count().' caixas abertos hoje';
            $kpis[] = [
                'rotulo' => 'Na gaveta agora', 'valor' => $moeda((float) $naGaveta), 'cor' => 'info', 'icone' => 'feather-inbox',
                'detalhe' => $detalheCaixa, 'detalheIcone' => 'feather-unlock', 'detalheCor' => 'text-success',
            ];
        }
    }

    $colunaKpi = match (count($kpis)) {
        1 => 'col-md-6 col-xl-4',
        2 => 'col-md-6',
        3 => 'col-md-6 col-xl-4',
        default => 'col-md-6 col-xxl-3',
    };

    // KPIs secundarios (contagens e total a receber).
    $miniKpis = [];
    if ($blocos->clientes) {
        $miniKpis[] = ['rotulo' => 'Clientes cadastrados', 'valor' => number_format($totalClientes, 0, ',', '.'), 'cor' => 'success', 'icone' => 'feather-users', 'extra' => null];
    }
    if ($blocos->servicos) {
        $miniKpis[] = ['rotulo' => 'Serviços cadastrados', 'valor' => number_format($servicosAtivos, 0, ',', '.'), 'cor' => 'info', 'icone' => 'feather-briefcase', 'extra' => null];
    }
    if ($blocos->aReceber) {
        $miniKpis[] = [
            'rotulo' => 'A receber', 'valor' => $moeda($totalContasReceber), 'cor' => 'warning', 'icone' => 'feather-dollar-sign',
            'extra' => $contasReceber === 1 ? '1 parcela pendente' : number_format($contasReceber, 0, ',', '.').' parcelas pendentes',
        ];
    }
    $colunaMini = count($miniKpis) >= 3 ? 'col-md-4' : 'col-md-6';

    // Com mais de uma unidade no filtro, as contas dizem de qual unidade sao (senao: tres "Caixa" iguais).
    $variasUnidades = $blocos->contas && $saldoPorConta->pluck('empresa_id')->unique()->count() > 1;
@endphp

@push('css')
<style>
    .dash-saudacao { font-size: 1.05rem; }
    .dash-saudacao .data { color: #6c757d; font-size: .9rem; }

    .kpi-card .kpi-label { font-size: .75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; letter-spacing: .04em; }
    .kpi-card .kpi-valor { font-size: 1.65rem; font-weight: 700; line-height: 1.15; font-variant-numeric: tabular-nums; }
    .kpi-card .kpi-delta { font-size: .8125rem; font-weight: 600; display: inline-flex; align-items: center; gap: .25rem; }
    .kpi-card .kpi-delta i { font-size: 14px; }
    .kpi-icon, .kpi-mini-icon {
        border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .kpi-icon { width: 44px; height: 44px; }
    .kpi-icon i { font-size: 18px; }
    .kpi-mini-icon { width: 38px; height: 38px; }

    .dash-secao { font-size: .8rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #64748b; margin: 1.75rem 0 .75rem; }

    .dash-contas .conta-nome { font-weight: 600; color: #283c50; }
    .dash-contas .conta-meta { font-size: .8125rem; color: #6c757d; }
    .dash-contas td { vertical-align: middle; }
    /* O rotulo so para leitor de tela ("Acoes") e absoluto: sem isto ele escapa da rolagem da tabela
       e alarga a pagina inteira no celular. */
    .dash-contas .table-responsive { position: relative; }

    .chart-card .card-body { min-height: 320px; }
</style>
@endpush

@section('content')
    {{-- Filtro de empresa --}}
    @include('partials.filtro-empresa-listagem')

    {{-- Saudacao + data --}}
    <div class="dash-saudacao mb-3">
        <span class="fw-semibold">Olá, {{ $primeiroNome ?: $usuario->nome }}!</span>
        <span class="data ms-2">{{ ucfirst(\App\Support\Relogio::agora()->locale('pt_BR')->isoFormat('dddd, D [de] MMMM [de] YYYY')) }}</span>
    </div>

    {{-- Atalhos: as tarefas mais frequentes do perfil, um clique a partir do inicio. --}}
    @if ($atalhos !== [])
    <div class="d-flex flex-wrap gap-2 mb-4" data-painel-bloco="atalhos">
        @foreach ($atalhos as $atalho)
            <a href="{{ $atalho['url'] }}" class="btn {{ $atalho['principal'] ? 'btn-primary' : 'btn-light-brand' }} mn-btn-acao mn-btn-acao-lg">
                <i class="{{ $atalho['icone'] }}" aria-hidden="true"></i>{{ $atalho['rotulo'] }}
            </a>
        @endforeach
    </div>
    @endif

    @unless ($blocos->algum())
        <div class="card" data-painel-bloco="boas-vindas">
            <div class="card-body d-flex align-items-start gap-3 py-4">
                <span class="kpi-icon bg-soft-primary text-primary"><i class="feather-compass" aria-hidden="true"></i></span>
                <div>
                    <h5 class="mb-1">Bem-vindo(a) ao Meu Negócio</h5>
                    <p class="mb-0 text-muted">
                        Use o menu ao lado para abrir as telas liberadas para você.
                        Se precisar de acesso a outra área, fale com o administrador da conta.
                    </p>
                </div>
            </div>
        </div>
    @endunless

    {{-- KPIs principais --}}
    @if ($kpis !== [])
    <div class="row g-3">
        @foreach ($kpis as $kpi)
        <div class="{{ $colunaKpi }}">
            <div class="card stretch stretch-full kpi-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="kpi-label mb-2">{{ $kpi['rotulo'] }}</div>
                            <div class="kpi-valor text-{{ $kpi['cor'] === 'dark' ? 'muted' : $kpi['cor'] }}">{{ $kpi['valor'] }}</div>
                            <div class="kpi-delta {{ $kpi['detalheCor'] }} mt-2">
                                <i class="{{ $kpi['detalheIcone'] }}" aria-hidden="true"></i>
                                <span>{{ $kpi['detalhe'] }}</span>
                            </div>
                        </div>
                        <span class="kpi-icon bg-soft-{{ $kpi['cor'] }} text-{{ $kpi['cor'] }}">
                            <i class="{{ $kpi['icone'] }}" aria-hidden="true"></i>
                        </span>
                    </div>
                </div>
            </div>
        </div>
        @endforeach
    </div>
    @endif

    {{-- KPIs secundarios --}}
    @if ($miniKpis !== [])
    <div class="row g-3 {{ $kpis !== [] ? 'mt-1' : '' }}">
        @foreach ($miniKpis as $mini)
        <div class="{{ $colunaMini }}">
            <div class="card stretch stretch-full">
                <div class="card-body py-3">
                    <div class="d-flex align-items-center gap-3">
                        <span class="kpi-mini-icon bg-soft-{{ $mini['cor'] }} text-{{ $mini['cor'] }}">
                            <i class="{{ $mini['icone'] }}" aria-hidden="true"></i>
                        </span>
                        <div>
                            <div class="fs-12 text-muted fw-semibold">{{ $mini['rotulo'] }}</div>
                            <div class="fw-bold fs-18 lh-1 mt-1">
                                {{ $mini['valor'] }}
                                @if ($mini['extra'])
                                    <small class="text-muted fs-12 fw-normal ms-1">{{ $mini['extra'] }}</small>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endforeach
    </div>
    @endif

    {{-- ── Atendimento ─────────────────────────────────────────────────── --}}
    @if ($blocos->agenda)
    <h2 class="dash-secao" data-painel-bloco="agenda">Atendimento</h2>
    <div class="row g-3">
        <div class="col-xl-7">
            <div class="card stretch stretch-full">
                <div class="card-header d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title mb-0">Próximos agendamentos de hoje</h5>
                    <a href="{{ route('agenda.index') }}" class="btn btn-light-brand mn-btn-acao">
                        <i class="feather-calendar" aria-hidden="true"></i>Abrir a agenda
                    </a>
                </div>
                <div class="card-body p-0">
                    @if ($proximosAgendamentos->isEmpty())
                        <div class="text-center text-muted py-5">
                            <i class="feather-inbox fs-1" aria-hidden="true"></i>
                            <p class="mb-0 mt-2">Nenhum agendamento para o restante de hoje.</p>
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Hora</th>
                                        <th>Cliente</th>
                                        <th>Serviço</th>
                                        <th>Situação</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($proximosAgendamentos as $ag)
                                        <tr>
                                            <td class="fw-semibold">{{ $ag->inicio->format('H:i') }}</td>
                                            <td>{{ $ag->cliente->nome ?? '-' }}</td>
                                            <td>{{ $ag->servico->nome ?? '-' }}</td>
                                            <td><span class="badge bg-{{ $ag->status->cor() }}">{{ $ag->status->label() }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-xl-5">
            <div class="card stretch stretch-full chart-card">
                <div class="card-header">
                    <h5 class="card-title mb-0">Agendamentos do mês por situação</h5>
                </div>
                <div class="card-body">
                    <div id="chart-status"></div>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- ── Financeiro ──────────────────────────────────────────────────── --}}
    @if ($blocos->algumFinanceiro())
    <h2 class="dash-secao" data-painel-bloco="financeiro">Financeiro</h2>
    @endif

    @if ($blocos->resultado)
    <div class="row g-3">
        <div class="col-12">
            <div class="card stretch stretch-full chart-card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h5 class="card-title mb-0">Receitas e despesas</h5>
                        <small class="text-muted">Últimos 6 meses, pelo que foi recebido e pago</small>
                    </div>
                    <div class="d-flex gap-3 align-items-center fs-13">
                        <span><span class="d-inline-block rounded-circle me-1" style="width:10px;height:10px;background:#25b865;" aria-hidden="true"></span>Receita</span>
                        <span><span class="d-inline-block rounded-circle me-1" style="width:10px;height:10px;background:#d13b4c;" aria-hidden="true"></span>Despesa</span>
                    </div>
                </div>
                <div class="card-body">
                    <div id="chart-fluxo"></div>
                </div>
            </div>
        </div>
    </div>
    @endif

    @if ($blocos->aReceber || $blocos->contas)
    @php $colunaFinanceiro = ($blocos->aReceber && $blocos->contas) ? 'col-xxl-6' : 'col-12'; @endphp
    <div class="row g-3 {{ $blocos->resultado ? 'mt-1' : '' }}">
        {{-- Parcelas a receber vencendo --}}
        @if ($blocos->aReceber)
        <div class="{{ $colunaFinanceiro }}">
            <div class="card stretch stretch-full">
                <div class="card-header d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title mb-0">A receber nos próximos 7 dias</h5>
                    <a href="{{ route('pagamentos.index', ['status' => 'pendente']) }}" class="btn btn-light-brand mn-btn-acao">
                        <i class="feather-list" aria-hidden="true"></i>Ver todas
                    </a>
                </div>
                <div class="card-body p-0">
                    @if ($parcelasVencendo->isEmpty())
                        <div class="text-center text-muted py-5">
                            <i class="feather-check-circle fs-1 text-success" aria-hidden="true"></i>
                            <p class="mb-0 mt-2">Nenhuma parcela vencendo nos próximos 7 dias.</p>
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Vencimento</th>
                                        <th>Cliente</th>
                                        <th class="text-end">Valor</th>
                                        <th>Situação</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($parcelasVencendo as $p)
                                        <tr>
                                            <td>{{ $p->data_vencimento->format('d/m/Y') }}</td>
                                            <td>{{ $p->pagamento->cliente->nome ?? '-' }}</td>
                                            <td class="text-end fw-semibold">{{ $moeda((float) ($p->valor - $p->valor_pago)) }}</td>
                                            <td>
                                                @php $vencida = $p->status === \App\Enums\StatusParcela::Vencido; @endphp
                                                <span class="badge bg-{{ $vencida ? 'danger' : 'warning' }}">{{ $vencida ? 'Vencida' : 'Pendente' }}</span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        @endif

        {{-- Contas: so a gaveta (Caixa) tem saldo controlado; banco/carteira sao rotulos de origem (ADR-0011). --}}
        @if ($blocos->contas)
        <div class="{{ $colunaFinanceiro }}">
            <div class="card stretch stretch-full dash-contas">
                <div class="card-header d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title mb-0">Contas</h5>
                    <a href="{{ route('contas.index') }}" class="btn btn-light-brand mn-btn-acao">
                        <i class="feather-layers" aria-hidden="true"></i>Ver todas as contas
                    </a>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Conta</th>
                                    <th class="text-end">Saldo</th>
                                    <th class="text-end"><span class="visually-hidden">Ações</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($saldoPorConta as $conta)
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="{{ $conta->tipo->icone() }} text-muted" aria-hidden="true"></i>
                                            <div>
                                                <div class="conta-nome">{{ $conta->nome }}</div>
                                                <div class="conta-meta">
                                                    {{ $conta->tipo->label() }}@if ($variasUnidades && $conta->empresa) · {{ $conta->empresa->nome }}@endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="text-end fw-semibold text-nowrap">
                                        @if($conta->ehProtegida())
                                            {{ $moeda($conta->saldo()) }}
                                        @else
                                            <span class="text-muted fw-normal fs-13">Saldo não controlado</span>
                                        @endif
                                    </td>
                                    <td class="text-end">
                                        <a href="{{ route('contas.extrato', $conta) }}" class="btn btn-light-brand mn-btn-acao" aria-label="Ver o extrato da conta {{ $conta->nome }}">
                                            <i class="feather-file-text" aria-hidden="true"></i>Extrato
                                        </a>
                                    </td>
                                </tr>
                                @empty
                                <tr><td colspan="3" class="text-center text-muted py-4">Nenhuma conta cadastrada.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>
    @endif
@endsection

@if ($blocos->agenda || $blocos->resultado)
@push('js')
<script src="{{ asset('assets/vendors/js/apexcharts.min.js') }}"></script>
<script @nonce>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof ApexCharts === 'undefined') {
        console.error('[dashboard] ApexCharts nao carregou');
        return;
    }

    const reais = function (v) {
        return 'R$ ' + Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const elFluxo = document.querySelector('#chart-fluxo');
    if (elFluxo) {
        const fluxo = @json($fluxoUltimos6Meses ?? []);
        new ApexCharts(elFluxo, {
            chart: { type: 'bar', height: 320, toolbar: { show: false }, fontFamily: 'inherit' },
            series: [
                { name: 'Receita', data: fluxo.map(m => m.receita) },
                { name: 'Despesa', data: fluxo.map(m => m.despesa) },
            ],
            xaxis: { categories: fluxo.map(m => m.label), labels: { style: { fontSize: '13px' } } },
            colors: ['#25b865', '#d13b4c'],
            plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
            dataLabels: { enabled: false },
            legend: { show: false },
            grid: { strokeDashArray: 4, borderColor: '#e9ecef' },
            yaxis: {
                labels: {
                    style: { fontSize: '12px' },
                    // Eixo curto e em portugues: "R$ 80 mil", nao "R$ 80.0k".
                    formatter: function (v) {
                        if (v >= 1000) return 'R$ ' + (v / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mil';
                        return 'R$ ' + Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 0 });
                    },
                },
            },
            tooltip: { y: { formatter: reais } },
        }).render();
    }

    const elStatus = document.querySelector('#chart-status');
    if (elStatus) {
        const status = @json($agendamentosPorStatusMes ?? []);
        const seriesStatus = status.map(s => s.total);
        const corPorStatus = { agendado: '#17a2b8', confirmado: '#3454d1', finalizado: '#25b865', cancelado: '#d13b4c' };
        const totalStatus = seriesStatus.reduce((a, b) => a + b, 0);

        if (totalStatus === 0) {
            elStatus.innerHTML = '<div class="text-center text-muted py-5"><i class="feather-inbox fs-1" aria-hidden="true"></i><p class="mb-0 mt-2">Nenhum agendamento neste mês.</p></div>';
        } else {
            new ApexCharts(elStatus, {
                chart: { type: 'donut', height: 320, fontFamily: 'inherit' },
                series: seriesStatus,
                labels: status.map(s => s.label),
                colors: status.map(s => corPorStatus[s.status] || '#6c757d'),
                legend: { position: 'bottom', fontSize: '13px' },
                plotOptions: {
                    pie: {
                        donut: {
                            size: '70%',
                            labels: {
                                show: true,
                                total: { show: true, label: 'Total', fontSize: '13px', color: '#6c757d', formatter: () => totalStatus },
                                value: { fontSize: '20px', fontWeight: 700 },
                            },
                        },
                    },
                },
                dataLabels: { enabled: false },
                stroke: { width: 2, colors: ['#fff'] },
                tooltip: { y: { formatter: function (v) { return v === 1 ? '1 agendamento' : v + ' agendamentos'; } } },
            }).render();
        }
    }
});
</script>
@endpush
@endif
