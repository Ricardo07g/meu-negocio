{{--
    Sino de pedidos de computador (spec 2026-12-22, 8.8): so para o Admin do sistema, quando o item
    esta ligado ou ha pedidos. Padrao de notificacoes do Duralux (`nxl-notifications-menu`). Sem a
    classe `dropdown` no wrapper, pelo mesmo motivo do menu do usuario (ver o comentario la): o
    common-init do tema abriria no hover e o clique fecharia.

    O total se atualiza a cada 60 s (public/js/mn-admin.js: `[data-sino-computadores]` com
    `data-url` e `data-total`), so com alguem mexendo na pagina nos ultimos 15 min e sem nunca tirar a
    pessoa da pagina; quando muda, aparece "Há pedidos novos — atualizar". Fora das telas de identidade.
--}}
@php $sino = app(\App\Modules\Seguranca\Services\ComputadorAutorizado::class)->sino(auth()->user()); @endphp
@if($sino !== null)
    @php $fuso = (string) config('auditoria.fuso'); @endphp
    <div class="nxl-h-item" data-sino-computadores data-url="{{ route('seguranca.computadores.pendentes') }}" data-total="{{ $sino['total'] }}">
        <button type="button" class="nxl-head-link border-0 bg-transparent position-relative" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                aria-expanded="false" aria-label="Pedidos de acesso: {{ $sino['total'] }}">
            <i class="feather-bell" aria-hidden="true"></i>
            <span class="badge bg-danger rounded-pill position-absolute top-0 start-100 translate-middle sino-contador" data-sino-contador @if($sino['total'] === 0) hidden @endif>{{ $sino['total'] }}</span>
        </button>
        <div class="dropdown-menu dropdown-menu-end nxl-h-dropdown nxl-notifications-menu" style="min-width: 22rem;">
            <div class="d-flex justify-content-between align-items-center notifications-head">
                <h6 class="fw-bold text-dark mb-0">Pedidos de acesso</h6>
                <span class="badge bg-soft-warning text-warning" data-sino-resumo>{{ $sino['total'] }} esperando</span>
            </div>
            <div class="px-3 pt-2" data-sino-novos hidden>
                <a href="{{ request()->fullUrl() }}" class="btn btn-sm btn-primary w-100"><i class="feather-refresh-cw me-1" aria-hidden="true"></i>Há pedidos novos — atualizar</a>
            </div>
            @forelse($sino['itens'] as $pedido)
                @php $quando = \Carbon\CarbonImmutable::instance($pedido->pedida_em)->setTimezone($fuso); @endphp
                <div class="notifications-item" style="cursor: default;">
                    <div class="notifications-desc">
                        <div class="fs-13 mb-1"><span class="fw-semibold">{{ $pedido->usuario?->nome }}</span> quer usar o sistema num computador novo</div>
                        <div class="fs-12 text-muted">@if($pedido->nome)“{{ $pedido->nome }}” · @endif{{ $pedido->navegador }} · {{ $quando->locale('pt_BR')->diffForHumans() }}</div>
                        <div class="d-flex gap-2 mt-2">
                            <form action="{{ route('seguranca.computadores.aprovar', $pedido) }}" method="POST">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-success" data-texto-carregando="Aprovando..."><i class="feather-check me-1" aria-hidden="true"></i>Aprovar</button>
                            </form>
                            <form action="{{ route('seguranca.computadores.recusar', $pedido) }}" method="POST"
                                  data-confirm="Recusar o pedido de {{ $pedido->usuario?->nome }}? Este computador continua sem acesso para essa pessoa.">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-outline-danger">Recusar</button>
                            </form>
                        </div>
                    </div>
                </div>
            @empty
                <div class="notifications-item" style="cursor: default;">
                    <div class="notifications-desc fs-13 text-muted">Nenhum pedido esperando.</div>
                </div>
            @endforelse
            <div class="text-center notifications-footer">
                <a href="{{ route('seguranca.computadores') }}" class="btn btn-sm btn-light w-100">Ver todos os pedidos</a>
            </div>
        </div>
    </div>
@endif
