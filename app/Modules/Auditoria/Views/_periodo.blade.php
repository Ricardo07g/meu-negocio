{{-- O seletor do periodo: o botao mostra o rotulo (Hoje · sabado, Esta semana, Periodo...) em cima
     e as datas embaixo; o menu traz os atalhos (links GET com os filtros) e um intervalo livre
     De/Ate. `data-bs-auto-close="outside"`: o menu nao fecha enquanto as datas sao escolhidas.
     O piso das datas e so uma dica da retencao — periodo antigo volta vazio, nao recusado. --}}
@php
    $atalhoAtual = $periodo->atalho();
    $piso = \Carbon\CarbonImmutable::parse($periodo->hoje)->subDays(max(1, (int) config('auditoria.retencao_dias')) - 1)->toDateString();
    $maximoNaTela = (int) config('auditoria.tela_max_dias');
@endphp
<div class="dropdown">
    <button type="button" class="aud-periodo-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside"
            aria-expanded="false" aria-label="Escolher o período: {{ $periodo->rotulo() }}, {{ $periodo->datas() }}">
        <span class="aud-periodo-rotulo" data-periodo-rotulo>{{ $periodo->rotulo() }}</span>
        <span class="aud-periodo-datas"><span data-periodo-datas>{{ $periodo->datas() }}</span><i class="feather-calendar" aria-hidden="true"></i></span>
    </button>

    <div class="dropdown-menu p-3 aud-periodo-pop">
        <div class="aud-pop-titulo">Atalhos</div>
        <div class="aud-atalhos">
            @foreach($atalhos as $chave => $atalho)
                <a href="{{ $urlTela($atalho->parametros()) }}" class="aud-atalho" data-atalho="{{ $chave }}" @if($atalhoAtual === $chave) aria-current="true" @endif>
                    {{ \App\Modules\Auditoria\Support\PeriodoAuditoria::rotuloDoAtalho($chave) }}
                    <small>{{ $atalho->umDia() ? \Carbon\CarbonImmutable::parse($atalho->de)->format('d/m') : $atalho->dias().' dias' }}</small>
                </a>
            @endforeach
        </div>

        <form method="GET" action="{{ route('auditoria.index') }}" class="aud-personalizado" data-periodo-personalizado data-sem-loading>
            <div class="aud-pop-titulo">Um dia ou um intervalo</div>
            @foreach($filtros->parametros() as $nome => $valor)
                <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
            @endforeach
            <div class="d-flex align-items-end gap-2">
                <div class="flex-grow-1">
                    <label class="form-label fs-11 mb-1" for="periodo-de">De</label>
                    <input type="date" id="periodo-de" name="de" value="{{ $periodo->de }}" min="{{ $piso }}" max="{{ $periodo->hoje }}"
                           class="form-control @error('de') is-invalid @enderror" required>
                </div>
                <div class="flex-grow-1">
                    <label class="form-label fs-11 mb-1" for="periodo-ate">Até</label>
                    <input type="date" id="periodo-ate" name="ate" value="{{ $periodo->ate }}" min="{{ $piso }}" max="{{ $periodo->hoje }}"
                           class="form-control @error('ate') is-invalid @enderror" required>
                </div>
                <button type="submit" class="btn btn-primary">Ver</button>
            </div>
            <p class="aud-pop-aviso">
                Para um dia só, use a mesma data nos dois campos. Na tela cabem até {{ $maximoNaTela }} dias; para mais, use Exportar.
            </p>
        </form>
    </div>
</div>
