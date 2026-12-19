{{-- O que merece o olhar do dono, no topo do dia: lista curta (as mais recentes) e, no
     cabecalho, quantas operacoes de cada tipo. Os tipos sao so o detalhe: uma operacao pode ter
     mais de um (o estorno tambem cancela as parcelas em aberto), e o total do card de resumo e
     o numero real. --}}
@php
    $tiposDoDia = collect(\App\Modules\Auditoria\Enums\TipoPontoDeAtencao::cases())
        ->filter(fn ($tipo) => ($resumo->pontosPorTipo[$tipo->value] ?? 0) > 0);
@endphp
<div class="card stretch stretch-full aud-pontos {{ $resumo->totalPontos > 0 ? 'com-pontos' : '' }}" id="pontos-de-atencao">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h5 class="card-title mb-0">
            <i class="feather-alert-triangle me-2 {{ $resumo->totalPontos > 0 ? 'text-danger' : 'text-muted' }}"></i>Pontos de atenção
        </h5>
        @if($tiposDoDia->isNotEmpty())
            <div class="aud-tipos">
                @foreach($tiposDoDia as $tipo)
                    <span class="badge bg-soft-{{ $tipo->cor() }} text-{{ $tipo->cor() }}">{{ $tipo->label() }} · {{ $resumo->pontosPorTipo[$tipo->value] }}</span>
                @endforeach
                <x-label-info content="Quantas ações tiveram cada motivo. Uma mesma ação pode ter mais de um — o estorno de uma venda também cancela as parcelas em aberto —, por isso a soma pode passar do total." />
            </div>
        @endif
    </div>
    <div class="card-body">
        @if($resumo->totalPontos === 0)
            <div class="aud-tudo-certo">
                <span class="aud-kpi-icone bg-soft-success text-success"><i class="feather-check-circle"></i></span>
                <div>
                    <div class="fw-semibold">Nada fora do comum neste dia</div>
                    <div class="fs-12 text-muted">
                        Exclusões, cancelamentos, estornos, caixa reaberto, mudanças de valor, de perfil ou da
                        verificação em duas etapas, tentativas de entrada e suspeitas de automação aparecem aqui.
                    </div>
                </div>
            </div>
        @else
            <ul class="aud-pontos-lista">
                @foreach($pontos as $ponto)
                    @php
                        $linhaDoPonto = $ponto['linha'];
                        $principal = $ponto['tipos'][0];
                    @endphp
                    <li class="aud-ponto">
                        <span class="aud-ponto-icone bg-soft-{{ $principal->cor() }} text-{{ $principal->cor() }}">
                            <i class="{{ $principal->icone() }}"></i>
                        </span>
                        <div class="flex-grow-1" style="min-width: 0;">
                            <div class="aud-frase">{{ $linhaDoPonto->frase }}</div>
                            <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                                <span class="fs-12 text-muted me-1">
                                    {{ $linhaDoPonto->hora }} · {{ $linhaDoPonto->pessoa }}@if($variasUnidades && $linhaDoPonto->unidade) · {{ $linhaDoPonto->unidade }}@endif
                                </span>
                                @foreach($ponto['tipos'] as $tipo)
                                    <span class="badge bg-soft-{{ $tipo->cor() }} text-{{ $tipo->cor() }}">{{ $tipo->label() }}</span>
                                @endforeach
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if($resumo->totalPontos > $pontos->count())
                <p class="fs-12 text-muted mb-0 mt-3">
                    <i class="feather-info me-1"></i>Mostrando os {{ $pontos->count() }} mais recentes de {{ $resumo->totalPontos }}.
                    Todos estão na linha do tempo, marcados em vermelho.
                </p>
            @endif
        @endif
    </div>
</div>
