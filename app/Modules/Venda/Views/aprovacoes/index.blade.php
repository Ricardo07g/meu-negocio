@extends('layouts.app')

@section('titulo', 'Aprovações de desconto - Meu Negócio')
@section('titulo-pagina', 'Aprovações de desconto')
@section('breadcrumb')
    <li class="breadcrumb-item">Atendimento</li>
    <li class="breadcrumb-item active">Aprovações de desconto</li>
@endsection

{{--
    Vendas > Aprovacoes de desconto (ADR-0040): o que espera esta pessoa em cima, o historico embaixo.
    So entra aqui o que ela pode decidir (unidade e teto) ou ja decidiu. Nao se aprova pela lista: o
    botao abre o pedido, com os itens e o motivo.
--}}
@php
    $reais = fn ($valor) => 'R$ '.number_format((float) $valor, 2, ',', '.');
    $quando = fn ($instante) => $instante ? \App\Support\Relogio::local($instante)->format('d/m/Y, H:i') : '—';
    $variasUnidades = $pendentes->concat($historico->items())->pluck('empresa_id')->unique()->count() > 1;
@endphp

@section('content')
    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">Esperando você @if($pendentes->isNotEmpty())<span class="badge bg-danger ms-1">{{ $pendentes->count() }}</span>@endif</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover tabela-empilha mb-0">
                <thead>
                    <tr>
                        <th>Quem pediu</th>
                        @if($variasUnidades)<th>Unidade</th>@endif
                        <th>Cliente</th>
                        <th>Venda</th>
                        <th>Desconto</th>
                        <th>Vence às</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pendentes as $pedido)
                        <tr>
                            <td data-label="Quem pediu"><span class="fw-semibold">{{ $pedido->solicitante?->nome ?? 'Pessoa excluída' }}</span></td>
                            @if($variasUnidades)<td data-label="Unidade">{{ $pedido->empresa?->nome }}</td>@endif
                            <td data-label="Cliente">{{ $pedido->foto['nome_cliente'] ?? 'Sem cliente' }}</td>
                            <td data-label="Venda">{{ $reais($pedido->valor_cobrado) }}</td>
                            <td data-label="Desconto"><span class="fw-semibold">{{ $pedido->percentualTexto() }}</span> <span class="text-muted">({{ $reais($pedido->valorDoDesconto()) }})</span></td>
                            <td data-label="Vence às">{{ \App\Support\Relogio::local($pedido->expira_em)->format('H:i') }}</td>
                            <td class="text-end">
                                <a href="{{ route('aprovacoes-desconto.show', $pedido->id) }}" class="btn btn-primary mn-btn-acao"><i class="feather-eye me-1" aria-hidden="true"></i>Ver pedido</a>
                            </td>
                        </tr>
                    @empty
                        <tr class="sem-registros"><td colspan="{{ $variasUnidades ? 7 : 6 }}" class="text-center text-muted py-4">Nenhum pedido esperando você.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">Histórico</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover tabela-empilha mb-0">
                <thead>
                    <tr>
                        <th>Pedido em</th>
                        <th>Quem pediu</th>
                        @if($variasUnidades)<th>Unidade</th>@endif
                        <th>Venda</th>
                        <th>Desconto</th>
                        <th>Situação</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($historico as $pedido)
                        <tr>
                            <td data-label="Pedido em">{{ $quando($pedido->pedido_em) }}</td>
                            <td data-label="Quem pediu">{{ $pedido->solicitante?->nome ?? 'Pessoa excluída' }}</td>
                            @if($variasUnidades)<td data-label="Unidade">{{ $pedido->empresa?->nome }}</td>@endif
                            <td data-label="Venda">{{ $reais($pedido->valor_cobrado) }}</td>
                            <td data-label="Desconto">{{ $pedido->percentualTexto() }}</td>
                            <td data-label="Situação">
                                <span>
                                    <x-badge-status :cor="$pedido->situacao->cor()" :label="$pedido->situacao->label()" />
                                    @if($pedido->aprovador)<span class="fs-12 text-muted" data-quem-decidiu>{{ $pedido->fraseDeQuemDecidiu() }}</span>@endif
                                </span>
                            </td>
                            <td class="text-end">
                                <a href="{{ route('aprovacoes-desconto.show', $pedido->id) }}" class="btn btn-light mn-btn-acao"><i class="feather-eye me-1" aria-hidden="true"></i>Ver</a>
                            </td>
                        </tr>
                    @empty
                        <tr class="sem-registros"><td colspan="{{ $variasUnidades ? 7 : 6 }}" class="text-center text-muted py-4">Nenhum pedido decidido ainda.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-paginacao :paginator="$historico" />
    </div>
@endsection
