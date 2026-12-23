{{--
    O sino do cabecalho: o que espera a decisao desta pessoa (`App\Support\Sino\PendenciasDoSino`) —
    computadores (so o Admin, ADR-0037) e descontos (ADR-0040). Padrao de notificacoes do Duralux
    (`nxl-notifications-menu`). Sem a classe `dropdown` no wrapper, pelo mesmo motivo do menu do usuario
    (ver o comentario la): o common-init do tema abriria no hover e o clique fecharia.

    Atualiza sozinho a cada 15 s (public/js/mn-admin.js, `[data-sino]`), so com alguem mexendo na
    pagina nos ultimos 15 min e sem nunca tirar a pessoa da pagina. O grupo de descontos e trocado
    inteiro (so tem links); o de computadores tem formularios com `data-confirm`, que perderiam o
    listener: ali aparece "Há pedidos novos — atualizar".
--}}
@php $sino = app(\App\Support\Sino\PendenciasDoSino::class)->para(auth()->user()); @endphp
@if($sino !== null)
    @php $fuso = (string) config('auditoria.fuso'); @endphp
    <!-- sino -->
    <div class="nxl-h-item" data-sino data-url="{{ route('sino.pendencias') }}" data-total="{{ $sino['total'] }}">
        <button type="button" class="nxl-head-link border-0 bg-transparent position-relative" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                aria-expanded="false" aria-label="Pedidos esperando você: {{ $sino['total'] }}">
            <i class="feather-bell" aria-hidden="true"></i>
            <span class="badge bg-danger rounded-pill position-absolute top-0 start-100 translate-middle sino-contador" data-sino-contador @if($sino['total'] === 0) hidden @endif>{{ $sino['total'] }}</span>
        </button>
        <div class="dropdown-menu dropdown-menu-end nxl-h-dropdown nxl-notifications-menu" style="min-width: min(22rem, 92vw);">
            <div class="d-flex justify-content-between align-items-center notifications-head">
                <h6 class="fw-bold text-dark mb-0">Esperando você</h6>
                <span class="badge bg-soft-warning text-warning" data-sino-resumo>{{ $sino['total'] }} esperando</span>
            </div>
            @if($sino['descontos'] !== null)
                <div data-sino-descontos>
                    <div class="px-3 pt-3 fs-12 fw-semibold text-muted">Descontos para aprovar</div>
                    <div data-sino-descontos-itens>@include('partials.sino-descontos', ['descontos' => $sino['descontos']])</div>
                    <div class="text-center notifications-footer">
                        <a href="{{ route('aprovacoes-desconto.index') }}" class="btn btn-sm btn-light w-100">Ver aprovações de desconto</a>
                    </div>
                </div>
            @endif
            {{-- O Admin tem sempre onde ver o aviso: o item pode ser ligado em outra aba depois desta pagina,
                 e a consulta contaria o pedido sem dizer de que. --}}
            @if($sino['computadores'] === null && auth()->user()->ehAdminDoSistema())
                <div data-sino-computadores data-total="0">
                    <div class="px-3 py-2" data-sino-novos hidden>
                        <a href="{{ request()->fullUrl() }}" class="btn btn-sm btn-primary w-100"><i class="feather-refresh-cw me-1" aria-hidden="true"></i>Há pedidos de acesso — atualizar</a>
                    </div>
                </div>
            @endif
            @if($sino['computadores'] !== null)
                <div data-sino-computadores data-total="{{ $sino['computadores']['total'] }}">
                    <div class="px-3 pt-3 fs-12 fw-semibold text-muted">Pedidos de acesso</div>
                    <div class="px-3 pt-2" data-sino-novos hidden>
                        <a href="{{ request()->fullUrl() }}" class="btn btn-sm btn-primary w-100"><i class="feather-refresh-cw me-1" aria-hidden="true"></i>Há pedidos novos — atualizar</a>
                    </div>
                @forelse($sino['computadores']['itens'] as $pedido)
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
                        <div class="notifications-desc fs-13 text-muted">Nenhum computador esperando.</div>
                    </div>
                    @endforelse
                    <div class="text-center notifications-footer">
                        <a href="{{ route('seguranca.computadores') }}" class="btn btn-sm btn-light w-100">Ver todos os pedidos</a>
                    </div>
                </div>
            @endif
        </div>
    </div>
    <!-- /sino -->
@endif
