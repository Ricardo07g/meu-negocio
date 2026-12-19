{{-- PDF do dia da auditoria (dompdf: tabelas e CSS simples, sem JS). O mesmo dia da tela, na
     ordem em que o dono le: de quem e qual recorte -> quanto aconteceu -> o que merece atencao
     -> a linha do tempo, mais recentes primeiro, uma linha por operacao (com os outros registros
     dela logo abaixo). Teto de `auditoria.pdf_max_linhas` atividades, com aviso visivel. --}}
@php
    $data = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $dia)->locale('pt_BR');
    $horario = config('auditoria.fuso') === 'America/Sao_Paulo' ? 'horário de Brasília' : 'fuso '.config('auditoria.fuso');
    // A unidade tem linha propria no cabecalho; os demais filtros (inclusive o ponto de atencao e
    // o "so eles", que mudam os numeros do PDF) vao em "Filtros". A mesma lista da frase da trilha
    // (FrasesManuais::auditoria).
    $recorte = array_filter([
        'Pessoa' => $pessoa,
        'Categoria' => $filtros->categoria?->label(),
        'Módulo' => $filtros->modulo?->label(),
        'Ponto de atenção' => $filtros->ponto?->label(),
        'Atenção' => $filtros->soAtencao ? 'só os pontos de atenção' : null,
    ]);
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Auditoria de {{ $data->format('d/m/Y') }} — {{ $rede->nome }}</title>
    <style>
        @page { margin: 16mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #212529; margin: 0; }
        .topo { border-bottom: 2px solid #333; padding-bottom: 8px; margin-bottom: 10px; }
        .topo-rotulo { font-size: 8pt; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; color: #666; }
        .topo-rede { font-size: 16pt; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .rotulo { color: #666; width: 80px; }
        .secao { font-size: 10pt; font-weight: bold; background: #eee; padding: 4px 8px; margin: 14px 0 6px; border-left: 3px solid #333; }
        .kpis td { width: 25%; padding: 6px 8px; border: 1px solid #ddd; vertical-align: top; }
        .kpi-rotulo { font-size: 7pt; font-weight: bold; text-transform: uppercase; color: #666; }
        .kpi-valor { font-size: 15pt; font-weight: bold; }
        .kpi-nota { font-size: 7.5pt; color: #666; }
        .perigo { color: #c0392b; }
        .aviso { margin: 10px 0; padding: 6px 8px; border: 1px solid #e0b252; background: #fff8e6; font-size: 8.5pt; }
        .vazio { padding: 6px 0; color: #666; }
        .pontos td { padding: 4px 6px; border-bottom: 1px dotted #bbb; vertical-align: top; }
        .selo { font-size: 7pt; font-weight: bold; color: #c0392b; }
        .tempo thead th { background: #333; color: #fff; padding: 5px 6px; font-size: 8pt; text-align: left; }
        .tempo tbody td { padding: 5px 6px; border-bottom: 1px solid #ddd; vertical-align: top; }
        .tempo tr { page-break-inside: avoid; }
        .tempo .hora { width: 40px; white-space: nowrap; }
        .tempo .quem { width: 110px; }
        .tempo .atencao td.hora { border-left: 2px solid #c0392b; }
        .detalhe { font-size: 7.5pt; color: #555; margin-top: 2px; }
        .detalhe-item { margin-top: 3px; padding-left: 8px; border-left: 1px solid #ccc; }
        .rodape { margin-top: 16px; font-size: 7pt; color: #999; text-align: center; }
    </style>
</head>
<body>

<div class="topo">
    <div class="topo-rotulo">Auditoria do dia</div>
    <div class="topo-rede">{{ $rede->nome }}</div>
    <table class="meta">
        <tr>
            <td class="rotulo">Dia</td>
            <td>{{ $data->isoFormat('dddd, D [de] MMMM [de] YYYY') }}</td>
            <td class="rotulo">Unidade</td>
            <td>{{ $unidade ?? 'Todas as unidades' }}</td>
        </tr>
        <tr>
            <td class="rotulo">Filtros</td>
            <td colspan="3">
                {{ $recorte === [] ? 'Nenhum' : collect($recorte)->map(fn ($valor, $campo) => "{$campo}: {$valor}")->join(' · ') }}
            </td>
        </tr>
        <tr>
            <td class="rotulo">Gerado por</td>
            <td>{{ $geradoPor }}</td>
            <td class="rotulo">Gerado em</td>
            <td>{{ $geradoEm->format('d/m/Y H:i') }} ({{ $horario }})</td>
        </tr>
    </table>
</div>

<div class="secao">Resumo</div>
<table class="kpis">
    <tr>
        <td>
            <div class="kpi-rotulo">Ações no dia</div>
            <div class="kpi-valor" data-resumo="acoes">{{ $resumo->operacoes }}</div>
            <div class="kpi-nota">{{ $resumo->atividades }} {{ $resumo->atividades === 1 ? 'registro' : 'registros' }}</div>
        </td>
        <td>
            <div class="kpi-rotulo">Pessoas ativas</div>
            <div class="kpi-valor" data-resumo="pessoas">{{ $resumo->porPessoa->count() }}</div>
        </td>
        <td>
            <div class="kpi-rotulo">Pontos de atenção</div>
            <div class="kpi-valor {{ $resumo->totalPontos > 0 ? 'perigo' : '' }}" data-resumo="pontos">{{ $resumo->totalPontos }}</div>
        </td>
        <td>
            <div class="kpi-rotulo">Por pessoa</div>
            <div class="kpi-nota">
                @forelse($resumo->porPessoa as $quem)
                    {{ $quem['nome'] }}: {{ $quem['operacoes'] }} {{ $quem['operacoes'] === 1 ? 'ação' : 'ações' }}@if($quem['atencao'] > 0) · {{ $quem['atencao'] }} de atenção @endif<br>
                @empty
                    Ninguém da equipe agiu logado
                @endforelse
            </div>
        </td>
    </tr>
</table>

@if($cortado)
    <div class="aviso">
        Este PDF mostra as {{ $limite }} atividades mais recentes de {{ $resumo->atividades }} do dia.
        A operação mais antiga desta lista pode estar incompleta. Para o dia inteiro, exporte a planilha deste dia.
    </div>
@endif

<div class="secao">Pontos de atenção</div>
@if($resumo->totalPontos === 0)
    <div class="vazio">Nada fora do comum neste dia.</div>
@else
    <table class="pontos">
        @foreach($pontos as $ponto)
            <tr>
                <td class="hora" style="width: 40px;">{{ $ponto['linha']->hora }}</td>
                <td>
                    {{ $ponto['linha']->frase }}
                    <div class="detalhe">
                        {{ $ponto['linha']->pessoa }}@if($variasUnidades && $ponto['linha']->unidade) · {{ $ponto['linha']->unidade }}@endif
                        · <span class="selo">{{ collect($ponto['tipos'])->map(fn ($tipo) => $tipo->label())->join(', ') }}</span>
                    </div>
                </td>
            </tr>
        @endforeach
    </table>
    @if($resumo->totalPontos > $pontos->count())
        <div class="detalhe">Mostrando os {{ $pontos->count() }} mais recentes de {{ $resumo->totalPontos }}. Todos estão na linha do tempo, marcados em vermelho.</div>
    @endif
@endif

<div class="secao">Linha do tempo <span style="font-weight: normal; font-size: 8pt;">· mais recentes primeiro · {{ $horario }}</span></div>
@if($linhas->isEmpty())
    <div class="vazio">{{ $filtros->algum() ? 'Nenhuma ação com esses filtros neste dia.' : 'Nenhuma movimentação neste dia.' }}</div>
@else
    <table class="tempo">
        <thead>
            <tr>
                <th class="hora">Hora</th>
                <th class="quem">Quem</th>
                <th>O que aconteceu</th>
            </tr>
        </thead>
        <tbody>
            @foreach($linhas as $linha)
                @php
                    $tipos = $linha->tiposDaOperacao();
                    $navegador = \App\Modules\Auditoria\Support\Navegador::resumir($linha->navegador);
                @endphp
                <tr class="{{ $tipos !== [] ? 'atencao' : '' }}">
                    <td class="hora">{{ $linha->hora }}</td>
                    <td class="quem">
                        {{ $linha->pessoa }}
                        @if($variasUnidades && $linha->unidade)<div class="detalhe">{{ $linha->unidade }}</div>@endif
                    </td>
                    <td>
                        {{ $linha->frase }}
                        @if($tipos !== [])
                            <span class="selo">· {{ collect($tipos)->map(fn ($tipo) => $tipo->label())->join(', ') }}</span>
                        @endif
                        @foreach($linha->mudancas as $mudanca)
                            <div class="detalhe">{{ $mudanca->campo }}: @if($mudanca->antes !== null){{ $mudanca->antes }} → @endif{{ $mudanca->depois ?? '—' }}</div>
                        @endforeach
                        @foreach($linha->subItens as $item)
                            <div class="detalhe detalhe-item">
                                {{ $item->hora }} · {{ $item->frase }}
                                @foreach($item->mudancas as $mudanca)
                                    <br>{{ $mudanca->campo }}: @if($mudanca->antes !== null){{ $mudanca->antes }} → @endif{{ $mudanca->depois ?? '—' }}
                                @endforeach
                            </div>
                        @endforeach
                        @if($linha->ip !== null || $navegador !== null)
                            <div class="detalhe">Origem: {{ collect([$linha->ip, $navegador])->filter()->join(' · ') }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<div class="rodape">Meu Negócio · auditoria de {{ $rede->nome }} · {{ $data->format('d/m/Y') }}</div>

</body>
</html>
