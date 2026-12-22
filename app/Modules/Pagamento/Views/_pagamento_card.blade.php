@php
    $collapseId = "pag-{$pagamento->id}";
    $tabResumoId = "pag-resumo-{$pagamento->id}";
    $tabParcelasId = "pag-parcelas-{$pagamento->id}";

    $valorPago = $pagamento->valorPago();
    $totalRecebido = $pagamento->totalRecebidoLiquido();
    $saldo = $pagamento->saldoRestante();
    $status = $pagamento->status;
    $cor = $status->cor();
    $statusLabel = $status->label();

    if ($pagamento->agendamento) {
        $origemTipo = 'Único';
        $origemBadge = 'bg-light text-dark border';
        $origemDetalhe = $pagamento->agendamento->servico->nome ?? '—';
    } elseif ($pagamento->vendaEtapas) {
        $origemTipo = 'Etapas';
        $origemBadge = 'bg-primary';
        $origemDetalhe = $pagamento->vendaEtapas->servico->nome ?? '—';
    } elseif ($pagamento->vendaProduto) {
        $origemTipo = 'Produto';
        $origemBadge = 'bg-warning';
        $origemDetalhe = $pagamento->vendaProduto->itens->pluck('descricao')->implode(', ') ?: '—';
    } else {
        $origemTipo = 'Outro';
        $origemBadge = 'bg-secondary';
        $origemDetalhe = '—';
    }

    $parcelas = $pagamento->parcelas;
    $pagas = $parcelas->where('status', \App\Enums\StatusParcela::Pago)->count();
    $totalAtivas = $parcelas->whereNotIn('status', [\App\Enums\StatusParcela::Cancelado])->count();
    $proxima = $pagamento->proximaParcela();
    $condicaoLabel = $pagamento->condicao_pagamento->label();
    $algumaVencida = $parcelas->contains(fn ($p) => $p->estaVencida());

    // Link para a tela de detalhes da venda que originou este pagamento.
    $rotaVenda = match (true) {
        (bool) $pagamento->agendamento_id => route('vendas.show', ['unico', $pagamento->agendamento_id]),
        (bool) $pagamento->venda_etapas_id => route('vendas.show', ['etapas', $pagamento->venda_etapas_id]),
        (bool) $pagamento->venda_produto_id => route('vendas.show', ['produto', $pagamento->venda_produto_id]),
        default => null,
    };
    // Receber, renegociar e cancelar parcela exigem `pagamento.editar` (mesma regra dos
    // requests das rotas de parcela): sem ela essas acoes nao aparecem.
    $podeEditarParcelas = auth()->user()->can('pagamento.editar');

    // So mostra o menu de acoes quando ha ao menos uma acao disponivel (evita
    // o botao de tres pontinhos abrindo um menu vazio numa venda cancelada).
    $temAcaoPagamento = ($rotaVenda && auth()->user()->can('agendamento.ver'))
        || $valorPago > 0
        || ($proxima && $podeEditarParcelas);
@endphp

<div class="d-flex align-items-stretch">
    <div class="d-flex align-items-stretch border-3 border-start border-{{ $cor }} rounded flex-grow-1" style="min-width: 0;">
        <button type="button"
                class="btn btn-link text-reset text-decoration-none shadow-none p-0 d-flex align-items-center mn-titulo-cabecalho"
                style="flex: 7 1 0; min-width: 0;"
                data-bs-toggle="collapse"
                data-bs-target="#{{ $collapseId }}"
                aria-expanded="false"
                aria-controls="{{ $collapseId }}">
            <div class="text-start px-3 py-2 mn-titulo-nome" style="flex: 4 1 0; min-width: 0;">
                {{-- O selo "x/y pagas" mora na linha do numero: dentro do nome cortado (reticencias) ele
                     sumia no celular. --}}
                <div class="fs-11 text-muted fw-medium">
                    #{{ $pagamento->id }}
                    @if($totalAtivas > 1)
                        <span class="badge bg-light text-dark ms-1">{{ $pagas }}/{{ $totalAtivas }} pagas</span>
                    @endif
                </div>
                <div class="fw-semibold text-truncate-1-line">
                    {{ $pagamento->cliente->nome ?? '—' }}
                    <span class="text-muted fw-normal">— {{ $origemDetalhe }}</span>
                </div>
            </div>
            <div class="text-start px-3 py-2 fs-12 text-muted mn-titulo-valores" style="flex: 3 1 0; min-width: 0;">
                <div>
                    Valor: <span class="fw-semibold text-body">R$ {{ number_format($pagamento->valor_total, 2, ',', '.') }}</span>
                </div>
                <div>
                    Data da venda: {{ \App\Support\Relogio::local($pagamento->created_at)?->format('d/m/Y') }}
                </div>
                @if($saldo > 0 && $algumaVencida)
                    <div class="text-danger mt-1">
                        A receber: <span class="fw-semibold">R$ {{ number_format($saldo, 2, ',', '.') }}</span>
                    </div>
                @endif
            </div>
        </button>
        <div class="d-flex align-items-center justify-content-end gap-2 pe-3 py-2 mn-titulo-situacao" style="flex: 3 1 0; min-width: 0;">
            <div class="d-flex flex-column align-items-end gap-1">
                <x-badge-status :cor="$cor" :label="$statusLabel" />
                <span class="badge {{ $origemBadge }}">{{ $origemTipo }}</span>
            </div>
            @if($temAcaoPagamento)
            <div class="dropdown">
                <a href="javascript:void(0);" class="avatar-text avatar-sm" data-bs-toggle="dropdown" data-bs-offset="0,10" aria-expanded="false">
                    <i class="feather-more-vertical"></i>
                </a>
                <ul class="dropdown-menu dropdown-menu-end">
                    @if($rotaVenda)
                        @can('agendamento.ver')
                        <li>
                            <a href="{{ $rotaVenda }}" class="dropdown-item">
                                <i class="feather-eye me-2"></i>Ver detalhes da venda
                            </a>
                        </li>
                        @endcan
                    @endif
                    @if($valorPago > 0)
                    <li>
                        <a href="javascript:void(0)" class="dropdown-item"
                           data-bs-toggle="modal" data-bs-target="#modalRecibo"
                           data-recibo-url="{{ route('pagamentos.recibo', $pagamento) }}"
                           data-recibo-titulo="Comprovante de Recebimento #{{ str_pad($pagamento->id, 6, '0', STR_PAD_LEFT) }}">
                            <i class="feather-printer me-2"></i>Imprimir comprovante
                        </a>
                    </li>
                    @endif
                    @if($proxima && $podeEditarParcelas)
                        <li>
                            <a href="{{ route('parcelas-pagamento.baixa-form', $proxima) }}" class="dropdown-item text-primary">
                                <i class="feather-plus-circle me-2"></i>Receber próxima parcela
                            </a>
                        </li>
                    @endif
                </ul>
            </div>
            @endif
        </div>
    </div>
</div>

<div class="collapse" id="{{ $collapseId }}">
    <div class="mt-3">
        <div class="card border-top-0 mb-0">
            <div class="card-header p-0">
                <ul class="nav nav-tabs flex-wrap w-100 text-center" role="tablist">
                    <li class="nav-item flex-fill border-top" role="presentation">
                        <a href="javascript:void(0);" class="nav-link active" data-bs-toggle="tab" data-bs-target="#{{ $tabResumoId }}" role="tab">
                            <i class="feather-file-text me-2"></i>Resumo
                        </a>
                    </li>
                    <li class="nav-item flex-fill border-top" role="presentation">
                        <a href="javascript:void(0);" class="nav-link" data-bs-toggle="tab" data-bs-target="#{{ $tabParcelasId }}" role="tab">
                            <i class="feather-layers me-2"></i>Parcelas
                            <span class="badge bg-light text-dark ms-1">{{ $parcelas->count() }}</span>
                        </a>
                    </li>
                </ul>
            </div>

            <div class="tab-content">
                {{-- Aba Resumo --}}
                <div class="tab-pane fade show active p-3" id="{{ $tabResumoId }}" role="tabpanel">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Data da venda</div>
                            <div class="fw-semibold">{{ \App\Support\Relogio::local($pagamento->created_at)?->format('d/m/Y H:i') }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Mês de referência</div>
                            <div class="fw-semibold">{{ $pagamento->mes_referencia->format('m/Y') }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Condição</div>
                            <div class="fw-semibold">{{ $condicaoLabel }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Origem</div>
                            <div class="fw-semibold"><span class="badge {{ $origemBadge }}">{{ $origemTipo }}</span></div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Valor total</div>
                            <div class="fw-semibold">R$ {{ number_format($pagamento->valor_total, 2, ',', '.') }}</div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Recebido (líquido)</div>
                            <div class="fw-semibold">R$ {{ number_format($totalRecebido, 2, ',', '.') }}</div>
                            @if(abs($totalRecebido - $valorPago) > 0.009)
                                <div class="fs-11 text-muted">Principal quitado: R$ {{ number_format($valorPago, 2, ',', '.') }}</div>
                            @endif
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Saldo restante</div>
                            <div class="fw-semibold {{ $saldo > 0 ? 'text-danger' : 'text-success' }}">
                                R$ {{ number_format($saldo, 2, ',', '.') }}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="fs-12 text-muted">Parcelas pagas</div>
                            <div class="fw-semibold">{{ $pagas }}/{{ $totalAtivas }}</div>
                        </div>
                        <div class="col-12">
                            <div class="fs-12 text-muted">Descrição origem</div>
                            <div class="fw-semibold">{{ $origemDetalhe }}</div>
                        </div>
                    </div>
                </div>

                {{-- Aba Parcelas --}}
                <div class="tab-pane fade p-0" id="{{ $tabParcelasId }}" role="tabpanel">
                    @if($parcelas->count())
                        <div class="table-responsive">
                            {{-- Coluna "Ações" so quando alguma parcela tem acao para a pessoa: quem so consulta, ou
                                 titulo ja quitado/cancelado, nao ve uma coluna vazia. --}}
                            @php $colunaAcoesParcelas = $podeEditarParcelas && $parcelas->contains(fn ($p) => in_array($p->status, [\App\Enums\StatusParcela::Pendente, \App\Enums\StatusParcela::Renegociado])); @endphp
                            <table class="table table-hover mb-0 align-middle">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Vencimento</th>
                                        <th>Status</th>
                                        <th>Forma</th>
                                        <th class="text-end">Valor</th>
                                        <th class="text-end">Pago</th>
                                        <th class="text-end">Desconto</th>
                                        <th class="text-end">Multa</th>
                                        <th class="text-end">Juros</th>
                                        @if($colunaAcoesParcelas)<th class="text-center">Ações</th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($parcelas as $parcela)
                                        @php
                                            $statusEfetivo = $parcela->statusEfetivo();
                                            $corParcela = $statusEfetivo->cor();
                                            $saldoP = $parcela->saldoRestante();
                                            $emAberto = in_array($parcela->status, [\App\Enums\StatusParcela::Pendente, \App\Enums\StatusParcela::Renegociado]);
                                            $podeBaixar = $podeEditarParcelas && $emAberto && $saldoP > 0;
                                            $podeRenegociar = $podeEditarParcelas && $emAberto;
                                            $podeCancelar = $podeEditarParcelas && $emAberto;
                                            $descontoTotal = (float) $parcela->baixas->sum('desconto');
                                            $multaTotal = (float) $parcela->baixas->sum('multa');
                                            $jurosTotal = (float) $parcela->baixas->sum('juros');
                                        @endphp
                                        <tr>
                                            <td>{{ $parcela->numero }}/{{ $parcela->total }}</td>
                                            <td>{{ $parcela->data_vencimento->format('d/m/Y') }}</td>
                                            <td><x-badge-status :cor="$corParcela" :label="$statusEfetivo->label()" /></td>
                                            <td>{{ $parcela->forma_pagamento_nome ?? '—' }}</td>
                                            <td class="text-end">R$ {{ number_format($parcela->valor, 2, ',', '.') }}</td>
                                            <td class="text-end">R$ {{ number_format($parcela->valorPagoLiquido(), 2, ',', '.') }}</td>
                                            <td class="text-end {{ $descontoTotal > 0 ? 'text-danger' : 'text-muted' }}">
                                                {{ $descontoTotal > 0 ? '-R$ ' . number_format($descontoTotal, 2, ',', '.') : '—' }}
                                            </td>
                                            <td class="text-end {{ $multaTotal > 0 ? 'text-warning' : 'text-muted' }}">
                                                {{ $multaTotal > 0 ? 'R$ ' . number_format($multaTotal, 2, ',', '.') : '—' }}
                                            </td>
                                            <td class="text-end {{ $jurosTotal > 0 ? 'text-warning' : 'text-muted' }}">
                                                {{ $jurosTotal > 0 ? 'R$ ' . number_format($jurosTotal, 2, ',', '.') : '—' }}
                                            </td>
                                            @if($colunaAcoesParcelas)
                                            <td class="text-center">
                                                @if($podeBaixar || $podeRenegociar || $podeCancelar)
                                                    <div class="dropdown d-inline-block">
                                                        <a href="javascript:void(0);" class="avatar-text avatar-sm" data-bs-toggle="dropdown">
                                                            <i class="feather-more-horizontal"></i>
                                                        </a>
                                                        <ul class="dropdown-menu dropdown-menu-end">
                                                            @if($podeBaixar)
                                                            <li>
                                                                <a href="{{ route('parcelas-pagamento.baixa-form', $parcela) }}" class="dropdown-item text-primary">
                                                                    <i class="feather-plus-circle me-2"></i>Receber
                                                                </a>
                                                            </li>
                                                            @endif
                                                            @if($podeRenegociar)
                                                            <li>
                                                                <a href="javascript:void(0);" class="dropdown-item js-renegociar-parcela"
                                                                   data-action="{{ route('parcelas-pagamento.renegociar', $parcela) }}"
                                                                   data-valor="{{ $parcela->valor }}"
                                                                   data-vencimento="{{ $parcela->data_vencimento->format('Y-m-d') }}">
                                                                    <i class="feather-refresh-cw me-2"></i>Renegociar
                                                                </a>
                                                            </li>
                                                            @endif
                                                            @if($podeCancelar)
                                                            <li>
                                                                <form action="{{ route('parcelas-pagamento.cancelar', $parcela) }}" method="POST" data-confirm="Cancelar esta parcela?">
                                                                    @csrf @method('PATCH')
                                                                    <button type="submit" class="dropdown-item text-danger">
                                                                        <i class="feather-x-circle me-2"></i>Cancelar
                                                                    </button>
                                                                </form>
                                                            </li>
                                                            @endif
                                                        </ul>
                                                    </div>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            @endif
                                        </tr>
                                        @if($parcela->observacao)
                                            <tr class="bg-light-subtle">
                                                <td colspan="{{ $colunaAcoesParcelas ? 10 : 9 }}" class="fs-12 text-muted">{{ $parcela->observacao }}</td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="text-center text-muted py-4">Nenhuma parcela.</div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
