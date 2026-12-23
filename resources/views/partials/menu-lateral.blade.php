{{-- Menu lateral. Quem decide o que aparece e `App\Support\Menu\MenuLateral` (permissao + licenca da
     unidade); aqui so se desenha. Secao vazia nem chega: sem titulo sobrando sem itens embaixo. --}}
@foreach($secoes as $secao)
    @if($secao->titulo !== null)
    <li class="nxl-item nxl-caption" data-menu-secao="{{ $secao->chave }}">
        <label>{{ $secao->titulo }}</label>
    </li>
    @endif
    @foreach($secao->itens as $item)
        @if($item->temFilhos())
        @php $aberto = $item->ativo(); @endphp
        <li class="nxl-item nxl-hasmenu {{ $aberto ? 'active nxl-trigger' : '' }}">
            {{-- `#` e nao `javascript:void(0)` (a CSP bloqueia URL javascript:); o mn-admin.js cancela o
                 clique, e o tema abre o submenu. --}}
            <a href="#" class="nxl-link" role="button" aria-expanded="{{ $aberto ? 'true' : 'false' }}">
                <span class="nxl-micon"><i class="{{ $item->icone }}" aria-hidden="true"></i></span>
                <span class="nxl-mtext">{{ $item->rotulo }}</span>
                <span class="nxl-arrow"><i class="feather-chevron-right" aria-hidden="true"></i></span>
            </a>
            <ul class="nxl-submenu" @if($aberto) style="display:block;" @endif>
                @foreach($item->filhos as $filho)
                <li class="nxl-item{{ $filho->ativo() ? ' active' : '' }}">
                    <a class="nxl-link" href="{{ $filho->url() }}" @if($filho->ativo()) aria-current="page" @endif>{{ $filho->rotulo }}@if($filho->contador > 0)
                        <span class="badge bg-danger rounded-pill ms-1" data-contador-menu>{{ $filho->contador }}<span class="visually-hidden"> {{ $filho->descricaoDoContador }}</span></span>@endif</a>
                </li>
                @endforeach
            </ul>
        </li>
        @else
        @php $atual = $item->ativo(); @endphp
        <li class="nxl-item{{ $atual ? ' active' : '' }}">
            <a href="{{ $item->url() }}" class="nxl-link" @if($atual) aria-current="page" @endif>
                <span class="nxl-micon"><i class="{{ $item->icone }}" aria-hidden="true"></i></span>
                <span class="nxl-mtext">{{ $item->rotulo }}</span>@if($item->contador > 0)
                <span class="badge bg-danger rounded-pill ms-1" data-contador-menu>{{ $item->contador }}<span class="visually-hidden"> {{ $item->descricaoDoContador }}</span></span>@endif
            </a>
        </li>
        @endif
    @endforeach
@endforeach
