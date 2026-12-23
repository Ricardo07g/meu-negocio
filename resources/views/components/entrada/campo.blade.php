{{--
    Campo das telas de entrada (spec 2026-12-23, secao 3): rotulo em cima, icone dentro e, na senha, o
    botao "Mostrar" (nasce `hidden`; o mn-entrada.js o revela, entao sem JS ele nao aparece). O erro do
    campo vira borda vermelha + mensagem embaixo, ligados por aria-describedby. A senha nunca volta
    preenchida. Atributos que nao sao props (required, autofocus, minlength...) vao para o <input>; o
    slot entra embaixo do campo (notas que a `descricao` aponta).
--}}
@props([
    'name',
    'id' => null,
    'label',
    'type' => 'text',
    'icone' => null,
    'autocomplete' => null,
    'value' => null,
    'mostrar' => false,
    'descricao' => null,
])
@php
    $id = $id ?? $name;
    $erro = $errors->first($name);
    $valor = $type === 'password' ? null : ($value ?? old($name));
    $descritores = trim(($erro ? $id.'-erro ' : '').($descricao ?? ''));
    $icones = [
        'envelope' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'cadeado' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'pessoa' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'loja' => '<path d="M3 9l1.5-5h15L21 9M3 9h18v11H3zM9 20v-6h6v6"/>',
    ];
@endphp
<div class="mn-entrada-bloco">
    <label for="{{ $id }}" class="mn-entrada-rotulo">{{ $label }}</label>
    <div @class(['mn-entrada-campo', 'com-mostrar' => $mostrar])>
        @if($icone && isset($icones[$icone]))
        <svg class="mn-entrada-icone" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $icones[$icone] !!}</svg>
        @endif
        <input type="{{ $type }}" id="{{ $id }}" name="{{ $name }}" @if($valor !== null) value="{{ $valor }}" @endif
               @if($autocomplete) autocomplete="{{ $autocomplete }}" @endif
               {{ $attributes->class(['form-control', 'is-invalid' => $erro]) }}
               @if($erro) aria-invalid="true" @endif @if($descritores !== '') aria-describedby="{{ $descritores }}" @endif>
        @if($mostrar)
        <button type="button" class="mn-entrada-mostrar" data-mostrar-senha="{{ $id }}" hidden aria-pressed="false" aria-label="Mostrar a senha">Mostrar</button>
        @endif
    </div>
    @if($erro)
    <div id="{{ $id }}-erro" class="invalid-feedback">{{ $erro }}</div>
    @endif
    {{-- Notas do campo (ex.: tentativas restantes na troca de senha), dentro do mesmo bloco. --}}
    {{ $slot }}
</div>
