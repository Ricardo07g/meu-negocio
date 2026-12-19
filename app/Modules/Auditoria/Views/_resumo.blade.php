{{-- Quanto aconteceu (ja com os filtros). "Acoes" sao operacoes: as linhas de uma mesma requisicao
     contam uma vez. O total de pontos de atencao vem pronto do service — NUNCA a soma dos tipos:
     um estorno tambem e cancelamento e contaria duas vezes. --}}
@php
    $nomes = $resumo->porPessoa->pluck('nome')->map(fn (string $nome): string => explode(' ', trim($nome))[0]);
    $quemFez = match (true) {
        $nomes->isEmpty() => 'Ninguém da equipe agiu logado',
        $nomes->count() <= 3 => $nomes->join(', ', ' e '),
        default => $nomes->take(2)->join(', ').' e mais '.($nomes->count() - 2),
    };
@endphp
<div class="row g-3">
    <div class="col-md-4">
        <div class="card stretch stretch-full">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="aud-kpi-rotulo mb-2">Ações no dia</div>
                        <div class="aud-kpi-valor text-primary" data-kpi="acoes">{{ $resumo->operacoes }}</div>
                        <div class="aud-kpi-nota mt-2">
                            @if($resumo->atividades > $resumo->operacoes)
                                {{ $resumo->atividades }} registros, agrupados por operação
                            @elseif($filtros->algum())
                                Com os filtros aplicados
                            @else
                                Alterações, acessos e exportações
                            @endif
                        </div>
                    </div>
                    <span class="aud-kpi-icone bg-soft-primary text-primary"><i class="feather-activity"></i></span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card stretch stretch-full">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div style="min-width: 0;">
                        <div class="aud-kpi-rotulo mb-2">Pessoas ativas</div>
                        <div class="aud-kpi-valor text-info" data-kpi="pessoas">{{ $resumo->porPessoa->count() }}</div>
                        <div class="aud-kpi-nota mt-2 text-truncate">{{ $quemFez }}</div>
                    </div>
                    <span class="aud-kpi-icone bg-soft-info text-info"><i class="feather-users"></i></span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card stretch stretch-full">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <div class="aud-kpi-rotulo mb-2">Pontos de atenção</div>
                        <div class="aud-kpi-valor {{ $resumo->totalPontos > 0 ? 'text-danger' : 'text-success' }}" data-kpi="pontos">{{ $resumo->totalPontos }}</div>
                        <div class="aud-kpi-nota mt-2">
                            @if($resumo->totalPontos > 0)
                                <a href="#pontos-de-atencao" class="text-danger fw-semibold">Ver o que aconteceu</a>
                            @else
                                Nada fora do comum
                            @endif
                        </div>
                    </div>
                    <span class="aud-kpi-icone {{ $resumo->totalPontos > 0 ? 'bg-soft-danger text-danger' : 'bg-soft-success text-success' }}">
                        <i class="{{ $resumo->totalPontos > 0 ? 'feather-alert-triangle' : 'feather-check-circle' }}"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>
