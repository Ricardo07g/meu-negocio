{{-- Os itens da linha do tempo: um cabecalho por hora (um dia: "18h") ou por dia (periodo:
     "sabado, 19/12/2026 · hoje") e as operacoes. Usado na pagina, dentro do <ol>, e sozinho no
     bloco JSON do "Carregar mais" — cada bloco abre com o cabecalho do seu primeiro grupo; o JS
     tira o repetido na emenda (mesmo `data-grupo` do ultimo da lista). Sem contagem por grupo:
     contar por hora local em SQL portavel nao vale o custo.
     Parametros: $linhas, $periodo, $partidas, $variasUnidades. --}}
@php $grupoAtual = null; @endphp
@foreach($linhas as $linha)
    @php
        $grupo = $periodo->umDia() ? $linha->momento->format('Y-m-d\TH') : $linha->momento->toDateString();
    @endphp
    @if($grupo !== $grupoAtual)
        @php $grupoAtual = $grupo; @endphp
        <li class="aud-grupo" data-grupo="{{ $grupo }}">
            @if($periodo->umDia())
                {{ $linha->momento->format('H') }}h
            @else
                {{ $linha->momento->locale('pt_BR')->isoFormat('dddd') }}, {{ $linha->momento->format('d/m/Y') }}{{ $linha->momento->toDateString() === $periodo->hoje ? ' · hoje' : '' }}
            @endif
        </li>
    @endif
    @include('auditoria::_linha', ['linha' => $linha])
@endforeach
