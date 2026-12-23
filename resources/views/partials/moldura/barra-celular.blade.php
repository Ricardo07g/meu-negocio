{{-- Barra azul do celular (so abaixo de 992 px): os atalhos que o menu da pessoa tem
     (App\Support\Menu\BarraDoCelular) e o "Menu", que abre a gaveta. Sem JS, o "Menu" leva ao
     #menu-principal e o CSS (:target) mostra a gaveta; com JS, o public/js/mn-painel.js abre e fecha. --}}
<nav class="mn-barra" data-barra-celular aria-label="Atalhos">
    @foreach($itens as $item)
    <a class="mn-barra-item" href="{{ $item->url() }}" @if($item->ativo()) aria-current="page" @endif>
        <i class="{{ $item->icone }}" aria-hidden="true"></i>
        <span>{{ $item->rotulo }}</span>
    </a>
    @endforeach
    <a class="mn-barra-item" href="#menu-principal" data-menu-abrir aria-controls="menu-principal" aria-expanded="false">
        <i class="feather-menu" aria-hidden="true"></i>
        <span>Menu</span>
    </a>
</nav>
