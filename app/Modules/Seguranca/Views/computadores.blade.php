@extends('layouts.app')

@section('titulo', 'Computadores autorizados - Meu Negócio')
@section('titulo-pagina', 'Computadores')
@section('breadcrumb')
    <li class="breadcrumb-item">Administração</li>
    <li class="breadcrumb-item">Segurança</li>
    <li class="breadcrumb-item active">Computadores</li>
@endsection

{{--
    Seguranca > Computadores (spec 2026-12-22, 8.8), so o Admin da rede: os pedidos esperando, quem
    esta autorizado (e ate quando) e o historico. Aprovar passa por "confirme que e voce"; recusar e
    revogar pedem a confirmacao do `data-confirm` do layout. Sem JS proprio: abas sao links.
--}}
@php
    $rotuloDoPrazo = match ($meses) { 1 => '1 mês', 12 => '1 ano', default => $meses.' meses' };
    $local = fn ($data) => $data ? \Carbon\CarbonImmutable::instance($data)->setTimezone($fuso) : null;
    $quando = function ($data) use ($local, $hoje): string {
        $d = $local($data);
        if ($d === null) return '—';
        return ($d->isSameDay($hoje) ? 'hoje' : $d->format('d/m/Y')).', '.$d->format('H:i');
    };
    $ultimoDia = fn ($expira) => $expira ? $local($expira)->subDay() : null;
    $pessoa = fn ($a) => $a->usuario?->nome ?? 'Pessoa excluída';
    $ehAdmin = fn ($a) => (bool) $a->usuario?->roles->contains(fn ($perfil) => $perfil->rede_id === null && $perfil->name === \App\Modules\PerfilAcesso\Models\PerfilAcesso::ADMIN);
    $perfil = fn ($a) => $a->usuario?->roles->first()?->name;
@endphp

@section('content')
    @if($itemLigado)
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" role="status">
            <i class="feather-monitor fs-5" aria-hidden="true"></i>
            <div class="flex-grow-1">
                <strong>Cada autorização vale por {{ $rotuloDoPrazo }}.</strong>
                Para mudar o prazo, vá em Configurações (isso cancela todas as autorizações).
            </div>
            <a href="{{ route('seguranca.configuracoes') }}" class="btn btn-light mn-btn-acao"><i class="feather-settings me-1" aria-hidden="true"></i>Configurações</a>
        </div>
    @else
        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status">
            <i class="feather-alert-circle fs-5" aria-hidden="true"></i>
            <div class="flex-grow-1">
                <strong>A exigência de computador autorizado está desligada:</strong> a equipe entra de qualquer computador.
                As autorizações abaixo voltam a valer se você ligar de novo.
            </div>
            <a href="{{ route('seguranca.configuracoes') }}" class="btn btn-light mn-btn-acao"><i class="feather-settings me-1" aria-hidden="true"></i>Configurações</a>
        </div>
    @endif

    <div class="card">
        <div class="card-header p-0 border-bottom-0">
            <ul class="nav nav-tabs px-3" role="tablist">
                <li class="nav-item">
                    <a class="nav-link {{ $aba === 'pedidos' ? 'active' : '' }}" href="{{ route('seguranca.computadores', ['aba' => 'pedidos']) }}" @if($aba === 'pedidos') aria-current="page" @endif>
                        Pedidos @if($totalPedidos > 0)<span class="badge bg-danger ms-1">{{ $totalPedidos }}</span>@endif
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link {{ $aba === 'autorizados' ? 'active' : '' }}" href="{{ route('seguranca.computadores', ['aba' => 'autorizados']) }}" @if($aba === 'autorizados') aria-current="page" @endif>
                        Autorizados ({{ $totalAutorizados }})
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link {{ $aba === 'encerrados' ? 'active' : '' }}" href="{{ route('seguranca.computadores', ['aba' => 'encerrados']) }}" @if($aba === 'encerrados') aria-current="page" @endif>
                        Recusados e encerrados
                    </a>
                </li>
            </ul>
        </div>

        <div class="table-responsive">
            @if($aba === 'pedidos')
                <table class="table table-hover mb-0">
                    <thead><tr><th>Pessoa</th><th>Computador</th><th>Pedido em</th><th class="text-end">Ações</th></tr></thead>
                    <tbody>
                        @forelse($itens as $a)
                            <tr>
                                <td><span class="fw-semibold">{{ $pessoa($a) }}</span>@if($perfil($a))<div class="fs-12 text-muted">{{ $perfil($a) }}</div>@endif</td>
                                <td>@if($a->nome)“{{ $a->nome }}”@else<span class="text-muted">sem nome</span>@endif<div class="fs-12 text-muted">{{ $a->navegador }}</div></td>
                                <td>{{ $quando($a->pedida_em) }}</td>
                                <td class="text-end text-nowrap">
                                    <form action="{{ route('seguranca.computadores.aprovar', $a) }}" method="POST" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-success mn-btn-acao" data-texto-carregando="Aprovando..."><i class="feather-check me-1" aria-hidden="true"></i>Aprovar</button>
                                    </form>
                                    <form action="{{ route('seguranca.computadores.recusar', $a) }}" method="POST" class="d-inline"
                                          data-confirm="Recusar o pedido de {{ $pessoa($a) }}? Este computador continua sem acesso para essa pessoa.">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-danger mn-btn-acao"><i class="feather-x me-1" aria-hidden="true"></i>Recusar</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-4">Nenhum pedido esperando.</td></tr>
                        @endforelse
                    </tbody>
                </table>

            @elseif($aba === 'autorizados')
                <table class="table table-hover mb-0">
                    <thead><tr><th>Pessoa</th><th>Computador</th><th>Aprovado</th><th>Vale até</th><th class="text-end">Ações</th></tr></thead>
                    <tbody>
                        @forelse($itens as $a)
                            @php
                                $fim = $ultimoDia($a->expira_em);
                                $faltam = $fim ? (int) $hoje->diffInDays($fim, false) : null;
                                $noUso = $emUso($a);
                            @endphp
                            <tr>
                                <td><span class="fw-semibold">{{ $pessoa($a) }}</span>@if($ehAdmin($a)) <span class="badge bg-soft-primary text-primary">Admin</span>@endif</td>
                                <td>
                                    @if($a->nome)“{{ $a->nome }}”@else<span class="text-muted">sem nome</span>@endif
                                    @if($noUso) <span class="badge bg-soft-success text-success">Este computador</span>@endif
                                    <div class="fs-12 text-muted">{{ $a->navegador }}</div>
                                </td>
                                <td>
                                    @if($a->forma === \App\Modules\Seguranca\Enums\FormaDeAprovacao::Admin)
                                        {{ $a->decididaPor?->nome ?? 'Admin' }}
                                    @else
                                        {{ $a->forma?->rotulo() }}
                                    @endif
                                    <div class="fs-12 text-muted">{{ $quando($a->decidida_em) }}</div>
                                </td>
                                <td>
                                    {{ $fim?->format('d/m/Y') }}
                                    @if($faltam !== null && $faltam <= 15)
                                        <span class="badge bg-soft-warning text-warning">{{ match (true) { $faltam <= 0 => 'vence hoje', $faltam === 1 => 'vence amanhã', default => "vence em {$faltam} dias" } }}</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <form action="{{ route('seguranca.computadores.revogar', $a) }}" method="POST" class="d-inline"
                                          data-confirm="Revogar o computador de {{ $pessoa($a) }}? Na próxima ação, ele pede autorização de novo.">
                                        @csrf
                                        <button type="submit" class="btn btn-light mn-btn-acao" @if($noUso) disabled title="Você está usando este computador agora" @endif><i class="feather-slash me-1" aria-hidden="true"></i>Revogar</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-4">Nenhum computador autorizado.</td></tr>
                        @endforelse
                    </tbody>
                </table>

            @else
                <table class="table table-hover mb-0">
                    <thead><tr><th>Pessoa</th><th>Computador</th><th>O que aconteceu</th><th>Quando</th></tr></thead>
                    <tbody>
                        @forelse($itens as $a)
                            <tr>
                                <td class="fw-semibold">{{ $pessoa($a) }}</td>
                                <td>@if($a->nome)“{{ $a->nome }}”@else<span class="text-muted">sem nome</span>@endif<div class="fs-12 text-muted">{{ $a->navegador }}</div></td>
                                <td>
                                    @if($a->situacao === \App\Modules\Seguranca\Enums\SituacaoDaAutorizacao::Recusada)
                                        <span class="badge bg-soft-danger text-danger">Recusado</span> @if($a->decididaPor) por {{ $a->decididaPor->nome }} @endif
                                    @elseif($a->situacao === \App\Modules\Seguranca\Enums\SituacaoDaAutorizacao::Aprovada)
                                        <span class="badge bg-soft-secondary text-secondary">Venceu o prazo</span>
                                    @else
                                        <span class="badge bg-soft-secondary text-secondary">{{ $a->motivo_encerramento?->rotulo() ?? 'Encerrado' }}</span>
                                        @if($a->encerradaPor) por {{ $a->encerradaPor->nome }} @endif
                                    @endif
                                </td>
                                {{-- A aprovada que venceu nao foi "encerrada" por ninguem: a data e a do vencimento. --}}
                                <td>{{ $quando($a->situacao === \App\Modules\Seguranca\Enums\SituacaoDaAutorizacao::Aprovada ? $a->expira_em : ($a->encerrada_em ?? $a->decidida_em)) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-4">Nada por aqui ainda.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
        </div>

        @if($itens->hasPages())
            <div class="card-footer">{{ $itens->links() }}</div>
        @endif
    </div>

    <p class="fs-12 text-muted mt-3 mb-0">
        <i class="feather-info me-1" aria-hidden="true"></i>Cada autorização vale para uma pessoa num navegador. Outro navegador, janela anônima ou limpar os dados do navegador pedem uma nova.
    </p>
@endsection
