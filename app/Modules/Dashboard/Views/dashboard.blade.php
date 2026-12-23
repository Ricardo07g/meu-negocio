@extends('layouts.app')

@php
    /** @var \App\Modules\Dashboard\Support\BlocosDoPainel $blocos */
    $usuario = auth()->user();
    $primeiroNome = explode(' ', trim((string) ($usuario->nome ?? '')))[0];
    $agora = \App\Support\Relogio::agora()->locale('pt_BR');
    $mesAnterior = $agora->copy()->subMonthNoOverflow()->isoFormat('MMMM');
    $moeda = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');
    $inteiro = fn (int $valor): string => number_format($valor, 0, ',', '.');

    // Cor de cada situacao do agendamento: a mesma na lista do dia e na rosca do mes.
    $tomDaSituacao = fn (string $situacao): string => match ($situacao) {
        'agendado' => 'amarelo',
        'confirmado' => 'azul',
        'finalizado' => 'verde',
        default => 'vermelho',
    };
    $etiquetaDoTom = ['azul' => 'mn-etiqueta-azul', 'verde' => 'mn-etiqueta-verde', 'amarelo' => 'mn-etiqueta-amarela', 'vermelho' => 'mn-etiqueta-vermelha'];
    $corDoTom = ['azul' => '--mn-azul-500', 'verde' => '--mn-verde-500', 'amarelo' => '--mn-amarelo-400', 'vermelho' => '--mn-vermelho-500'];

    // Variacao contra o mes anterior. Sem base (mes anterior zerado) nao ha percentual honesto:
    // o pe diz que nao ha com o que comparar em vez de inventar +100%.
    $variacao = function (float $atual, float $anterior): ?float {
        if ($anterior <= 0) {
            return null;
        }

        return round((($atual - $anterior) / $anterior) * 100, 1);
    };
    // A cor diz se e bom: receita subindo ou despesa caindo e verde; receita caindo, vermelho;
    // despesa subindo, amarelo (spec secao 7.2).
    $peDaVariacao = function (?float $delta, bool $subirEBom) use ($mesAnterior): array {
        if ($delta === null) {
            return ['texto' => "Sem dados de {$mesAnterior} para comparar", 'icone' => 'feather-minus', 'tom' => null];
        }
        if ($delta == 0.0) {
            return ['texto' => "Igual a {$mesAnterior}", 'icone' => 'feather-minus', 'tom' => null];
        }
        $subiu = $delta > 0;

        return [
            'texto' => number_format(abs($delta), 1, ',', '.').'% '.($subiu ? 'mais' : 'menos')." que {$mesAnterior}",
            'icone' => $subiu ? 'feather-trending-up' : 'feather-trending-down',
            'tom' => $subiu === $subirEBom ? 'bom' : ($subirEBom ? 'ruim' : 'atencao'),
        ];
    };

    // Os numeros do dia: so os do perfil, e a grade se ajusta a quantos sobraram.
    $numeros = [];
    if ($blocos->agenda) {
        $numeros[] = [
            'rotulo' => 'Agendamentos hoje', 'valor' => $inteiro($agendamentosHoje), 'icone' => 'feather-calendar', 'tom' => 'azul',
            'pe' => ['texto' => $aindaPorVir === 0 ? 'Nenhum ainda por vir' : $inteiro($aindaPorVir).' ainda por vir', 'icone' => 'feather-clock', 'tom' => null],
        ];
    }
    if ($blocos->resultado) {
        $numeros[] = [
            'rotulo' => 'Receita do mês', 'valor' => $moeda($receitaMes), 'icone' => 'feather-trending-up', 'tom' => 'verde',
            'pe' => $peDaVariacao($variacao($receitaMes, $receitaMesAnterior), true),
        ];
        $numeros[] = [
            'rotulo' => 'Despesas do mês', 'valor' => $moeda($despesaMes), 'icone' => 'feather-trending-down', 'tom' => 'vermelho',
            'pe' => $peDaVariacao($variacao($despesaMes, $despesaMesAnterior), false),
        ];
    }
    if ($blocos->aReceber) {
        $numeros[] = [
            'rotulo' => 'A receber', 'valor' => $moeda($totalContasReceber), 'icone' => 'feather-dollar-sign', 'tom' => 'amarelo',
            'pe' => ['texto' => $contasReceber === 1 ? '1 parcela em aberto' : $inteiro($contasReceber).' parcelas em aberto', 'icone' => null, 'tom' => null],
        ];
    }

    // O caixa vira aviso (spec secao 7.3). Com "Todas", soma o que ha nas gavetas das unidades.
    $avisoDoCaixa = null;
    if ($blocos->caixa) {
        $abertas = $caixasAbertos->pluck('empresa_id')->unique()->count();
        $naGaveta = $moeda((float) $caixasAbertos->sum(fn ($caixa) => $caixa->saldoCalculado()));
        $varias = $unidadesNoFiltro > 1;

        $avisoDoCaixa = match (true) {
            $abertas === 0 => ['tom' => 'amarelo', 'icone' => 'feather-lock', 'abrir' => true,
                'texto' => $varias ? 'Caixas de hoje fechados' : 'Caixa de hoje fechado'],
            $abertas >= $unidadesNoFiltro => ['tom' => 'verde', 'icone' => 'feather-unlock', 'abrir' => false,
                'texto' => ($varias ? 'Caixas de hoje abertos' : 'Caixa de hoje aberto')." · {$naGaveta} na gaveta"],
            default => ['tom' => 'amarelo', 'icone' => 'feather-unlock', 'abrir' => false,
                'texto' => "{$abertas} de {$unidadesNoFiltro} caixas abertos · {$naGaveta} na gaveta"],
        };
    }

    // A rosca do mes: fatias na ordem da legenda, com as cores dos tokens.
    $rosca = null;
    if ($blocos->agenda) {
        $ordem = ['finalizado' => 0, 'confirmado' => 1, 'agendado' => 2, 'cancelado' => 3];
        $fatias = collect($agendamentosPorStatusMes)->sortBy(fn (array $s) => $ordem[$s['status']] ?? 9)->values();
        $totalDoMes = (int) $fatias->sum('total');
        if ($totalDoMes > 0) {
            $partes = [];
            $acumulado = 0.0;
            foreach ($fatias as $fatia) {
                if ($fatia['total'] === 0) {
                    continue;
                }
                $fim = $acumulado + ($fatia['total'] / $totalDoMes) * 100;
                $partes[] = sprintf('var(%s) %.2f%% %.2f%%', $corDoTom[$tomDaSituacao($fatia['status'])], $acumulado, $fim);
                $acumulado = $fim;
            }
            $rosca = ['fatias' => $fatias, 'total' => $totalDoMes, 'fundo' => 'conic-gradient('.implode(', ', $partes).')'];
        }
    }

    // Com mais de uma unidade no filtro, as contas dizem de qual unidade sao (senao: tres "Caixa" iguais).
    $variasUnidades = $blocos->contas && $saldoPorConta->pluck('empresa_id')->unique()->count() > 1;
@endphp

@section('titulo', 'Início - Meu Negócio')
@section('titulo-pagina', $primeiroNome !== '' ? 'Olá, '.$primeiroNome : 'Olá!')
@section('subtitulo-pagina', ucfirst($agora->isoFormat('dddd, D [de] MMMM')))
{{-- Sem nenhum numero no painel, trocar a unidade nao mudaria nada: nada de seletor sem efeito. --}}
@if ($blocos->algum())
    @section('unidade-no-topo', '1')
@endif

@section('content')
<div class="mn-inicio">
    @unless ($blocos->algum())
        <div class="mn-cartao mn-boas-vindas" data-painel-bloco="boas-vindas">
            <span class="mn-numero-icone mn-tom-azul"><i class="feather-compass" aria-hidden="true"></i></span>
            <div>
                <h2 class="mn-bloco-titulo">Bem-vindo(a) ao Meu Negócio</h2>
                <p class="mb-0">
                    Use o menu para abrir as telas liberadas para você.
                    Se precisar de acesso a outra área, fale com o administrador da conta.
                </p>
            </div>
        </div>
    @endunless

    {{-- O caixa de hoje, em aviso. O botao so aparece para quem pode usar a tela do Caixa (ADR-0035). --}}
    @if ($avisoDoCaixa)
        <div class="mn-aviso mn-aviso-{{ $avisoDoCaixa['tom'] }} mn-aviso-caixa" data-painel-bloco="caixa">
            <i class="{{ $avisoDoCaixa['icone'] }}" aria-hidden="true"></i>
            <span class="mn-aviso-texto">{{ $avisoDoCaixa['texto'] }}</span>
            @can('viewAny', \App\Modules\Caixa\Models\Caixa::class)
                @if ($avisoDoCaixa['abrir'] && auth()->user()->can('create', \App\Modules\Caixa\Models\Caixa::class))
                    <a href="{{ route('caixas.index') }}" class="mn-botao mn-botao-secundario">Abrir caixa</a>
                @else
                    <a href="{{ route('caixas.index') }}" class="mn-botao mn-botao-secundario">Ver caixa</a>
                @endif
            @endcan
        </div>
    @endif

    {{-- Os numeros do dia: uma familia so --}}
    @if ($numeros !== [])
        <div class="mn-numeros" data-quantos="{{ count($numeros) }}">
            @foreach ($numeros as $numero)
                <div class="mn-cartao mn-numero" data-painel-numero>
                    <span class="mn-numero-icone mn-tom-{{ $numero['tom'] }}"><i class="{{ $numero['icone'] }}" aria-hidden="true"></i></span>
                    <p class="mn-numero-rotulo">{{ $numero['rotulo'] }}</p>
                    <p class="mn-numero-valor">{{ $numero['valor'] }}</p>
                    <p class="mn-numero-pe{{ $numero['pe']['tom'] ? ' mn-numero-pe-'.$numero['pe']['tom'] : '' }}">
                        @if ($numero['pe']['icone'])<i class="{{ $numero['pe']['icone'] }}" aria-hidden="true"></i>@endif
                        <span>{{ $numero['pe']['texto'] }}</span>
                    </p>
                </div>
            @endforeach
        </div>
    @endif

    {{-- Agenda de hoje e a rosca do mes, lado a lado no computador --}}
    @if ($blocos->agenda)
        <div class="mn-painel-duas">
            <section class="mn-cartao mn-bloco" data-painel-bloco="agenda" aria-labelledby="titulo-agenda-de-hoje">
                <div class="mn-bloco-cab">
                    <h2 class="mn-bloco-titulo" id="titulo-agenda-de-hoje">Agenda de hoje</h2>
                    <a href="{{ route('agenda.index') }}" class="mn-botao mn-botao-secundario">
                        <i class="feather-calendar" aria-hidden="true"></i>Abrir a agenda
                    </a>
                </div>
                @if ($agendaDeHoje['itens']->isEmpty())
                    <p class="mn-bloco-vazio">Nenhum agendamento para hoje.</p>
                @else
                    <ul class="mn-agenda">
                        @foreach ($agendaDeHoje['itens'] as $ag)
                            @php $tom = $tomDaSituacao($ag->status->value); @endphp
                            <li class="mn-agenda-linha" data-agenda-linha>
                                <span class="mn-agenda-hora">{{ $ag->inicio->format('H:i') }}</span>
                                <span class="mn-agenda-barra mn-tom-{{ $tom }}" aria-hidden="true"></span>
                                <span class="mn-agenda-quem">
                                    <span class="mn-agenda-nome">{{ $ag->cliente->nome ?? 'Cliente não informado' }}</span>
                                    <span class="mn-agenda-servico">{{ collect([$ag->servico?->nome, $ag->atendente?->nome])->filter()->implode(' · ') }}</span>
                                </span>
                                <span class="mn-etiqueta {{ $etiquetaDoTom[$tom] }}">{{ $ag->status->label() }}</span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($agendaDeHoje['total'] > $agendaDeHoje['itens']->count())
                        <p class="mn-agenda-mais">e mais {{ $inteiro($agendaDeHoje['total'] - $agendaDeHoje['itens']->count()) }} na agenda</p>
                    @endif
                @endif
            </section>

            <section class="mn-cartao mn-bloco" aria-labelledby="titulo-agendamentos-do-mes">
                <div class="mn-bloco-cab">
                    <h2 class="mn-bloco-titulo" id="titulo-agendamentos-do-mes">Agendamentos do mês</h2>
                </div>
                <div id="chart-status" class="mn-bloco-corpo">
                    @if ($rosca === null)
                        <p class="mn-bloco-vazio">Nenhum agendamento neste mês.</p>
                    @else
                        <div class="mn-rosca-area">
                            <div class="mn-rosca" style="background: {{ $rosca['fundo'] }};" aria-hidden="true">
                                <div class="mn-rosca-furo"><span><b>{{ $inteiro($rosca['total']) }}</b>no mês</span></div>
                            </div>
                            <ul class="mn-rosca-legenda" aria-label="{{ $inteiro($rosca['total']) }} agendamentos no mês, por situação">
                                @foreach ($rosca['fatias'] as $fatia)
                                    <li>
                                        <span class="mn-rosca-ponto mn-tom-{{ $tomDaSituacao($fatia['status']) }}" aria-hidden="true"></span>
                                        {{ $fatia['label'] }}s
                                        <b>{{ $inteiro($fatia['total']) }}</b>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    @endif

    {{-- Abaixo da dobra: o financeiro, com os mesmos dados e regras --}}
    @if ($blocos->algumFinanceiro())
    <div class="mn-painel-financeiro" data-painel-bloco="financeiro">
        @if ($blocos->resultado)
            <section class="mn-cartao mn-bloco" aria-labelledby="titulo-receitas-e-despesas">
                <div class="mn-bloco-cab">
                    <div>
                        <h2 class="mn-bloco-titulo" id="titulo-receitas-e-despesas">Receitas e despesas</h2>
                        <p class="mn-bloco-sub">Últimos 6 meses, pelo que foi recebido e pago</p>
                    </div>
                    <div class="mn-legenda">
                        <span><span class="mn-rosca-ponto mn-tom-verde" aria-hidden="true"></span>Receita</span>
                        <span><span class="mn-rosca-ponto mn-tom-vermelho" aria-hidden="true"></span>Despesa</span>
                    </div>
                </div>
                <div id="chart-fluxo" class="mn-grafico"></div>
            </section>
        @endif

        @if ($blocos->aReceber || $blocos->contas)
        <div class="mn-painel-duas mn-painel-duas-iguais">
            @if ($blocos->aReceber)
                <section class="mn-cartao mn-bloco" aria-labelledby="titulo-a-receber">
                    <div class="mn-bloco-cab">
                        <h2 class="mn-bloco-titulo" id="titulo-a-receber">A receber nos próximos 7 dias</h2>
                        <a href="{{ route('pagamentos.index', ['status' => 'pendente']) }}" class="mn-botao mn-botao-secundario">
                            <i class="feather-list" aria-hidden="true"></i>Ver todas
                        </a>
                    </div>
                    @if ($parcelasVencendo->isEmpty())
                        <p class="mn-bloco-vazio">Nenhuma parcela vencendo nos próximos 7 dias.</p>
                    @else
                        <ul class="mn-parcelas">
                            @foreach ($parcelasVencendo as $p)
                                @php $vencida = $p->status === \App\Enums\StatusParcela::Vencido; @endphp
                                <li class="mn-parcela">
                                    <span class="mn-parcela-data">{{ $p->data_vencimento->format('d/m') }}</span>
                                    <span class="mn-parcela-cliente">{{ $p->pagamento->cliente->nome ?? 'Cliente não informado' }}</span>
                                    <span class="mn-parcela-valor">{{ $moeda((float) ($p->valor - $p->valor_pago)) }}</span>
                                    <span class="mn-etiqueta {{ $vencida ? 'mn-etiqueta-vermelha' : 'mn-etiqueta-amarela' }}">{{ $vencida ? 'Vencida' : 'Pendente' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            {{-- Contas: so a gaveta (Caixa) tem saldo controlado; banco/carteira sao rotulos de origem (ADR-0011). --}}
            @if ($blocos->contas)
                <section class="mn-cartao mn-bloco" aria-labelledby="titulo-contas">
                    <div class="mn-bloco-cab">
                        <h2 class="mn-bloco-titulo" id="titulo-contas">Contas</h2>
                        <a href="{{ route('contas.index') }}" class="mn-botao mn-botao-secundario">
                            <i class="feather-layers" aria-hidden="true"></i>Ver todas as contas
                        </a>
                    </div>
                    @if ($saldoPorConta->isEmpty())
                        <p class="mn-bloco-vazio">Nenhuma conta cadastrada.</p>
                    @else
                        <ul class="mn-contas">
                            @foreach ($saldoPorConta as $conta)
                                <li class="mn-conta">
                                    <i class="{{ $conta->tipo->icone() }} mn-conta-icone" aria-hidden="true"></i>
                                    <span class="mn-conta-quem">
                                        <span class="mn-conta-nome">{{ $conta->nome }}</span>
                                        <span class="mn-conta-meta">{{ $conta->tipo->label() }}@if ($variasUnidades && $conta->empresa) · {{ $conta->empresa->nome }}@endif</span>
                                    </span>
                                    <span class="mn-conta-saldo">
                                        @if ($conta->ehProtegida())
                                            {{ $moeda($conta->saldo()) }}
                                        @else
                                            <span class="mn-conta-sem-saldo">Saldo não controlado</span>
                                        @endif
                                    </span>
                                    <a href="{{ route('contas.extrato', $conta) }}" class="mn-botao mn-botao-secundario mn-conta-extrato" aria-label="Ver o extrato da conta {{ $conta->nome }}">
                                        <i class="feather-file-text" aria-hidden="true"></i>Extrato
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </div>
        @endif
    </div>
    @endif
</div>
@endsection

@if ($blocos->resultado)
@push('js')
<script src="{{ asset('assets/vendors/js/apexcharts.min.js') }}"></script>
<script @nonce>
document.addEventListener('DOMContentLoaded', function () {
    const elFluxo = document.querySelector('#chart-fluxo');
    if (!elFluxo) {
        return;
    }
    if (typeof ApexCharts === 'undefined') {
        console.error('[painel] ApexCharts nao carregou');
        return;
    }

    // As cores e a fonte vem dos tokens (public/css/mn-tokens.css): nada de cor solta no script.
    const estilo = getComputedStyle(document.documentElement);
    const token = function (nome) { return estilo.getPropertyValue(nome).trim(); };
    const reais = function (v) {
        return 'R$ ' + Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    };

    const fluxo = @json($fluxoUltimos6Meses ?? []);
    // No celular nao cabe "Jul/26" em cada coluna: fica so o mes.
    const estreito = window.matchMedia('(max-width: 575.98px)').matches;
    const rotulos = fluxo.map(m => estreito ? m.label.split('/')[0] : m.label);
    new ApexCharts(elFluxo, {
        chart: { type: 'bar', height: 300, toolbar: { show: false }, fontFamily: token('--mn-fonte-texto') },
        series: [
            { name: 'Receita', data: fluxo.map(m => m.receita) },
            { name: 'Despesa', data: fluxo.map(m => m.despesa) },
        ],
        xaxis: { categories: rotulos, labels: { style: { fontSize: '13px', colors: token('--mn-tinta-suave') } } },
        colors: [token('--mn-verde-500'), token('--mn-vermelho-500')],
        plotOptions: { bar: { borderRadius: 6, columnWidth: '55%' } },
        dataLabels: { enabled: false },
        legend: { show: false },
        grid: { strokeDashArray: 4, borderColor: token('--mn-linha') },
        yaxis: {
            labels: {
                style: { fontSize: '12px', colors: token('--mn-tinta-suave') },
                // Eixo curto e em portugues: "R$ 80 mil", nao "R$ 80.0k".
                formatter: function (v) {
                    if (v >= 1000) return 'R$ ' + (v / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mil';
                    return 'R$ ' + Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 0 });
                },
            },
        },
        tooltip: { y: { formatter: reais } },
    }).render();
});
</script>
@endpush
@endif
