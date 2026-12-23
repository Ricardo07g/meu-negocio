{{-- Cartao translucido no rodape do painel azul. --}}
@props(['titulo'])
<div class="mn-entrada-recado">
    <strong>{{ $titulo }}</strong>
    <p>{{ $slot }}</p>
</div>
