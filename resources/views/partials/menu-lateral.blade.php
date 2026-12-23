{{-- Menu lateral. Quem decide o que aparece e `App\Support\Menu\MenuLateral` (permissao + licenca da
     unidade); aqui so se desenha. Secao vazia nem chega: sem titulo sobrando sem itens embaixo.
     A secao recolhida (o "Ajustes") vem ABERTA no HTML: sem JS, tudo fica alcancavel. O
     public/js/mn-painel.js fecha ao carregar quando a tela atual nao e de dentro dela
     (`data-ajustes-fechar-ao-carregar`) e abre/fecha no clique. --}}
@foreach($secoes as $secao)
    @if($secao->recolhida)
    @php $soma = $secao->contador(); @endphp
    <div class="mn-menu-recolhida" data-menu-secao="{{ $secao->chave }}">
        <button type="button" class="mn-menu-item mn-menu-alternar" data-ajustes-alternar aria-expanded="true" aria-controls="menu-{{ $secao->chave }}">
            <span class="mn-menu-icone"><i class="feather-sliders" aria-hidden="true"></i></span>
            <span class="mn-menu-rotulo">{{ $secao->titulo }}</span>
            @if($soma > 0)<span class="mn-contador" data-contador-secao>{{ $soma }}<span class="visually-hidden"> esperando aqui dentro</span></span>@endif
            <i class="feather-chevron-down mn-menu-seta" aria-hidden="true"></i>
        </button>
        <div class="mn-menu-recolhida-conteudo" id="menu-{{ $secao->chave }}" data-ajustes-conteudo @if(! $secao->aberta()) data-ajustes-fechar-ao-carregar @endif>
            @foreach($secao->blocos() as $bloco => $itens)
                @if($bloco !== '')<p class="mn-menu-bloco">{{ $bloco }}</p>@endif
                @foreach($itens as $item)
                    @include('partials.menu-lateral-item', ['item' => $item])
                @endforeach
            @endforeach
        </div>
    </div>
    @else
        @if($secao->titulo !== null)
        <p class="mn-menu-grupo" data-menu-secao="{{ $secao->chave }}">{{ $secao->titulo }}</p>
        @endif
        @foreach($secao->itens as $item)
            @include('partials.menu-lateral-item', ['item' => $item])
        @endforeach
    @endif
@endforeach
