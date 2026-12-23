{{-- Lista com ✓ do painel azul das telas de entrada, com o titulo do grupo em caixa alta. --}}
@props(['titulo' => null, 'itens' => []])
@if($titulo)
<p class="mn-entrada-grupo">{{ $titulo }}</p>
@endif
<ul class="mn-entrada-lista">
    @foreach($itens as $item)
    <li><span aria-hidden="true">✓</span>{{ $item }}</li>
    @endforeach
</ul>
