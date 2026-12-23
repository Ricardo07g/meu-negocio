{{-- Passos numerados do painel azul: os anteriores ao atual com ✓, o atual destacado. --}}
@props(['passos' => [], 'atual' => 0])
<ol class="mn-entrada-passos">
    @foreach($passos as $i => $passo)
    <li @class(['feito' => $i < $atual, 'atual' => $i === $atual]) @if($i === $atual) aria-current="step" @endif>
        <span class="mn-entrada-passo-numero" aria-hidden="true">{{ $i < $atual ? '✓' : $i + 1 }}</span>
        <span>@if($i < $atual)<span class="visually-hidden">Feito: </span>@endif{{ $passo }}</span>
    </li>
    @endforeach
</ol>
