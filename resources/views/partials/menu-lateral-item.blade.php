{{-- Um item do menu lateral (partials.menu-lateral). Item com filhos vira um subtitulo com os filhos
     embaixo: hoje nenhum item usa, mas o dado (`ItemDoMenu::filhos`) ainda aceita. --}}
@if($item->temFilhos())
    <p class="mn-menu-bloco">{{ $item->rotulo }}</p>
    @foreach($item->filhos as $filho)
        @include('partials.menu-lateral-item', ['item' => $filho])
    @endforeach
@else
    @php $atual = $item->ativo(); @endphp
    <a href="{{ $item->url() }}" class="mn-menu-item{{ $atual ? ' mn-menu-item-atual' : '' }}" @if($atual) aria-current="page" @endif>
        <span class="mn-menu-icone"><i class="{{ $item->icone }}" aria-hidden="true"></i></span>
        <span class="mn-menu-rotulo">{{ $item->rotulo }}</span>@if($item->contador > 0)
        <span class="mn-contador" data-contador-menu>{{ $item->contador }}<span class="visually-hidden"> {{ $item->descricaoDoContador }}</span></span>@endif
    </a>
@endif
