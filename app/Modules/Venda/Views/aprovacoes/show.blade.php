@extends('layouts.app')

@section('titulo', 'Pedido de desconto - Meu Negócio')
@section('titulo-pagina', 'Pedido de desconto')
@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('aprovacoes-desconto.index') }}">Aprovações de desconto</a></li>
    <li class="breadcrumb-item active">Pedido</li>
@endsection

{{--
    O pedido como o servidor o fotografou (ADR-0040): e exatamente esta venda que a aprovacao libera.
    Os valores da foto estao em centavos.
--}}
@php
    $foto = $pedido->foto;
    $reais = fn ($valor) => 'R$ '.number_format((float) $valor, 2, ',', '.');
    $centavos = fn ($valor) => $reais(((int) $valor) / 100);
    $hora = fn ($instante) => \App\Support\Relogio::local($instante)->format('d/m/Y \à\s H:i');
    $pagamento = $foto['pagamento'] ?? [];
    $carne = $pagamento['carne'] ?? null;
    $servico = $foto['servico'] ?? null;
    $quemPediu = $pedido->solicitante?->nome ?? 'Pessoa excluída';
    $pendente = $pedido->situacao === \App\Enums\SituacaoAprovacaoDesconto::Pendente;
    $recusado = $pedido->situacao === \App\Enums\SituacaoAprovacaoDesconto::Recusado;
    // Sem data propria, a venda de produto sai com a do dia em que for salva.
    $diaDoPedido = \App\Support\Relogio::local($pedido->pedido_em)->toDateString();
    $dataDaVenda = $servico ? null : ($foto['data'] ?? $diaDoPedido);
@endphp

@section('content')
    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <h4 class="mb-1">{{ $quemPediu }} pede {{ $pedido->percentualTexto() }} de desconto</h4>
                    <div class="text-muted">{{ $pedido->empresa?->nome }} · pedido em {{ $hora($pedido->pedido_em) }}</div>
                </div>
                <div class="text-end">
                    <x-badge-status :cor="$pedido->situacao->cor()" :label="$pedido->situacao->label()" class="fs-13" />
                    @if($pendente)
                        <div class="text-muted mt-1">Vence às {{ \App\Support\Relogio::local($pedido->expira_em)->format('H:i') }}</div>
                    @endif
                </div>
            </div>

            <div class="alert alert-info mb-0" role="note">
                <div class="fw-semibold mb-1">Motivo</div>
                <div class="text-break">{{ $pedido->motivo }}</div>
            </div>

            @if($pedido->decidido_em)
                <div class="alert alert-{{ $recusado ? 'danger' : 'success' }} mt-3 mb-0">
                    <div class="fw-semibold">{{ $recusado ? 'Recusado' : 'Aprovado' }} por {{ $pedido->aprovador?->nome ?? 'pessoa excluída' }} em {{ $hora($pedido->decidido_em) }}</div>
                    @if($recusado)<div class="text-break mt-1">{{ $pedido->motivo_recusa }}</div>@endif
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h5 class="card-title mb-0">O que está sendo vendido</h5></div>
        <div class="table-responsive">
            <table class="table tabela-empilha mb-0">
                <thead>
                    <tr>
                        <th>{{ $servico ? 'Serviço' : 'Produto' }}</th>
                        <th class="text-end">{{ $servico ? 'Sessões' : 'Quantidade' }}</th>
                        <th class="text-end">Tabela</th>
                        <th class="text-end">Cobrado</th>
                        <th class="text-end">Desconto</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($foto['linhas'] ?? [] as $linha)
                        @php $diferenca = (int) $linha['tabela'] - (int) $linha['cobrado']; @endphp
                        <tr>
                            <td data-label="{{ $servico ? 'Serviço' : 'Produto' }}"><span class="fw-semibold text-break">{{ $linha['nome_item'] }}</span></td>
                            <td data-label="{{ $servico ? 'Sessões' : 'Quantidade' }}" class="text-end">{{ $linha['quantidade'] }}</td>
                            <td data-label="Tabela" class="text-end">{{ $centavos($linha['tabela']) }}</td>
                            <td data-label="Cobrado" class="text-end">{{ $centavos($linha['cobrado']) }}</td>
                            <td data-label="Desconto" class="text-end">
                                @if($diferenca > 0)
                                    {{ $centavos($diferenca) }} ({{ \App\Support\Percentual::texto($diferenca * 100 / max(1, (int) $linha['tabela'])) }})
                                @elseif($diferenca < 0)
                                    {{ $centavos(-$diferenca) }} a mais
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-body border-top">
            <div class="row g-3">
                <div class="col-6 col-md-3">
                    <div class="fs-12 text-muted">Total de tabela</div>
                    <div class="fw-semibold">{{ $reais($pedido->valor_tabela) }}</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="fs-12 text-muted">Desconto</div>
                    <div class="fw-semibold text-danger">{{ $reais($pedido->valorDoDesconto()) }} ({{ $pedido->percentualTexto() }})</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="fs-12 text-muted">Total da venda</div>
                    <div class="fw-semibold">{{ $reais($pedido->valor_cobrado) }}</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="fs-12 text-muted">Limite de quem pediu</div>
                    <div class="fw-semibold">{{ \App\Support\Percentual::texto((float) $pedido->limite_solicitante) }}</div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <div class="fs-12 text-muted">Cliente</div>
                    <div class="fw-semibold text-break">{{ $foto['nome_cliente'] ?? 'Sem cliente (venda de balcão)' }}</div>
                </div>
                @if($dataDaVenda)
                    <div class="col-md-6">
                        <div class="fs-12 text-muted">Data da venda</div>
                        <div class="fw-semibold">{{ \Carbon\Carbon::parse($dataDaVenda)->format('d/m/Y') }}</div>
                        @if($dataDaVenda !== $diaDoPedido)
                            <div class="text-danger fw-semibold" data-venda-retroativa><i class="feather-alert-triangle me-1" aria-hidden="true"></i>É diferente do dia do pedido.</div>
                        @endif
                    </div>
                @endif
                @if($servico)
                    <div class="col-md-6">
                        <div class="fs-12 text-muted">Profissional</div>
                        <div class="fw-semibold">{{ $servico['nome_atendente'] ?: '—' }}</div>
                    </div>
                    <div class="col-md-6">
                        <div class="fs-12 text-muted">{{ count($servico['sessoes']) > 1 ? 'Sessões' : 'Horário' }}</div>
                        @foreach($servico['sessoes'] as $sessao)
                            <div class="fw-semibold">{{ $sessao === '' ? '—' : \Carbon\Carbon::parse($sessao)->format('d/m/Y \à\s H:i') }}</div>
                        @endforeach
                    </div>
                @endif
                <div class="col-md-6">
                    <div class="fs-12 text-muted">Pagamento</div>
                    @foreach($pagamento['recebimentos'] ?? [] as $recebimento)
                        <div class="fw-semibold">
                            {{ $recebimento['nome_forma'] }}@if(($recebimento['parcelas_cartao'] ?? 1) > 1) em {{ $recebimento['parcelas_cartao'] }}x @endif
                            · {{ $centavos($recebimento['valor']) }}
                        </div>
                    @endforeach
                    @if($carne)
                        @forelse($carne['parcelas'] as $parcela)
                            <div class="text-muted">{{ $parcela['numero'] }}ª parcela: {{ $centavos($parcela['valor']) }} em {{ \Carbon\Carbon::parse($parcela['vencimento'])->format('d/m/Y') }}</div>
                        @empty
                            <div class="text-muted">{{ $carne['numero_parcelas'] }} parcelas, a primeira em {{ \Carbon\Carbon::parse($carne['primeiro_vencimento'])->format('d/m/Y') }}</div>
                        @endforelse
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if($pendente && ! $pedido->solicitantePodeVender())
        <div class="alert alert-warning" role="status">{{ $quemPediu }} não usa mais o sistema: não há o que decidir, e o pedido vence sozinho.</div>
    @elseif($pendente && auth()->user()->can('aprovar', $pedido))
        <div class="card">
            <div class="card-body">
                <p class="mb-3">A aprovação vale só para esta venda, por {{ \App\Modules\Venda\Services\AprovacoesDeDesconto::MINUTOS }} minutos. Se algo mudar na venda, {{ $quemPediu }} precisa pedir de novo.</p>
                <div class="d-flex flex-wrap gap-2">
                    <form action="{{ route('aprovacoes-desconto.aprovar', $pedido->id) }}" method="POST" data-confirmar-identidade="descontos">
                        @csrf
                        <button type="submit" class="btn btn-success mn-btn-acao mn-btn-acao-lg" data-texto-carregando="Aprovando..."><i class="feather-check me-1" aria-hidden="true"></i>Aprovar desconto</button>
                    </form>
                    <button type="button" class="btn btn-outline-danger mn-btn-acao mn-btn-acao-lg" data-bs-toggle="collapse" data-bs-target="#recusar-desconto" aria-expanded="{{ $errors->has('motivo') ? 'true' : 'false' }}" aria-controls="recusar-desconto"><i class="feather-x me-1" aria-hidden="true"></i>Recusar</button>
                </div>

                <div class="collapse {{ $errors->has('motivo') ? 'show' : '' }}" id="recusar-desconto">
                    <form action="{{ route('aprovacoes-desconto.recusar', $pedido->id) }}" method="POST" class="mt-3">
                        @csrf
                        <label class="form-label" for="motivo-recusa">Por que recusar? {{ $quemPediu }} vai ler este motivo.</label>
                        <textarea name="motivo" id="motivo-recusa" rows="3" maxlength="{{ \App\Modules\Venda\Services\AprovacoesDeDesconto::MOTIVO_MAX }}" required class="form-control @error('motivo') is-invalid @enderror">{{ old('motivo') }}</textarea>
                        @error('motivo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <button type="submit" class="btn btn-danger mn-btn-acao mn-btn-acao-lg mt-2" data-texto-carregando="Recusando..."><i class="feather-x me-1" aria-hidden="true"></i>Recusar o pedido</button>
                    </form>
                </div>
            </div>
        </div>
    @endif

    <x-show-botoes :voltar="route('aprovacoes-desconto.index')" />
@endsection
