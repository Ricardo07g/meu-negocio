@extends('layouts.auth')

@section('titulo', 'Computador não liberado - Meu Negócio')
@section('sem-voltar-ao-site', '1')

{{--
    Computador autorizado (spec 2026-12-22, 8.5): a barreira `exigir.computador.autorizado` traz aqui
    quem nao tem autorizacao valida NESTE navegador. Estados: `pedir` (com o motivo, quando a
    autorizacao anterior venceu, foi revogada ou caiu pela mudanca de prazo), `esperando`, `recusado`
    `admin` (o link foi para o e-mail do proprio Admin e ainda vale) e `admin-sem-link` (nenhum link
    valendo para este navegador: o teto de links por hora segurou o envio, ou ja ha pedidos abertos em
    outros navegadores e a chegada a tela nao substitui nenhum — o botao pede de proposito).

    JS da tela: resources/js/computador-autorizacao.js — raiz `[data-computador-autorizacao]` com
    `data-estado` e `data-situacao-url`; nos estados `esperando` e `admin` (nunca em `admin-sem-link`) consulta a situacao a cada
    5 s e, aprovada, vai ao `destino`. Sem JS, o botao "Verificar agora" recarrega a tela.
--}}
@section('content')
    @php
        $pedidaEm = $autorizacao?->pedida_em ? \Carbon\CarbonImmutable::instance($autorizacao->pedida_em)->setTimezone($fuso) : null;
        $dia = $pedidaEm === null ? null : ($pedidaEm->isSameDay(now($fuso)) ? 'hoje' : 'em '.$pedidaEm->format('d/m'));
        $decididaEm = $autorizacao?->decidida_em ? \Carbon\CarbonImmutable::instance($autorizacao->decidida_em)->setTimezone($fuso) : null;
    @endphp

    <div data-computador-autorizacao data-estado="{{ $estado }}" data-situacao-url="{{ route('computador.autorizacao.situacao') }}">
        @if($estado === 'pedir')
            @if($motivo)
                <div class="alert alert-warning fs-13 mb-3" role="status">{{ $motivo }}</div>
            @endif
            <h2 class="fs-20 fw-bolder mb-2">Este computador ainda não foi liberado para você</h2>
            <p class="fs-13 text-muted mb-4">
                {{ $primeiroNome }}, a sua empresa só permite usar o sistema em computadores aprovados por um Admin.
                Peça a autorização abaixo: o Admin recebe o pedido e aprova.
            </p>

            <form action="{{ route('computador.autorizacao.pedir') }}" method="POST" class="w-100">
                @csrf
                <div class="mb-3">
                    <label for="nome" class="form-label fw-semibold">Onde fica este computador? <span class="fw-normal text-muted">(opcional)</span></label>
                    <input type="text" id="nome" name="nome" maxlength="40" value="{{ old('nome') }}" placeholder="Ex.: Recepção, Caixa, Sala 2"
                           class="form-control @error('nome') is-invalid @enderror" aria-describedby="nome-ajuda">
                    @error('nome') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    <div id="nome-ajuda" class="fs-12 text-muted mt-1">Ajuda o Admin a reconhecer o pedido.</div>
                </div>
                <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Enviando...">
                    <i class="feather-send me-2" aria-hidden="true"></i>Pedir autorização
                </button>
            </form>
            <p class="fs-12 text-muted mt-3 mb-0">
                A autorização vale para este navegador. Outro navegador, janela anônima ou limpar os dados do navegador pedem uma nova.
            </p>

        @elseif($estado === 'esperando')
            <div class="text-center">
                <div class="spinner-border text-primary mb-3" role="status" aria-hidden="true"></div>
                <h2 class="fs-20 fw-bolder mb-2">Pedido enviado. Aguardando aprovação</h2>
            </div>
            <div class="alert alert-info fs-13 my-3" role="status">
                Avisamos os Admins por e-mail e no sistema. <strong>Pode deixar esta tela aberta:</strong>
                assim que aprovarem, o sistema abre sozinho.
            </div>
            <p class="fs-12 text-muted mb-3">
                Pedido feito {{ $dia }} às {{ $pedidaEm?->format('H:i') }} · {{ $autorizacao?->navegador }}@if($autorizacao?->nome) · “{{ $autorizacao->nome }}”@endif
            </p>
            <a href="{{ route('computador.autorizacao') }}" class="btn btn-light w-100" data-verificar-agora>
                <i class="feather-refresh-cw me-2" aria-hidden="true"></i>Verificar agora
            </a>
            <p class="fs-12 text-muted mt-3 mb-0" data-aviso-consulta hidden></p>

        @elseif($estado === 'recusado')
            <h2 class="fs-20 fw-bolder mb-2">O pedido foi recusado</h2>
            <p class="fs-13 text-muted mb-4">
                {{ $decididaPor ?? 'Um Admin' }} recusou o acesso deste computador em {{ $decididaEm?->format('d/m') }} às {{ $decididaEm?->format('H:i') }}.
                Se isso for um engano, fale com o responsável da sua empresa.
            </p>
            <form action="{{ route('computador.autorizacao.pedir') }}" method="POST" class="w-100">
                @csrf
                <input type="hidden" name="nome" value="{{ $autorizacao?->nome }}">
                <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Enviando...">
                    <i class="feather-send me-2" aria-hidden="true"></i>Pedir de novo
                </button>
            </form>

        @elseif($estado === 'admin-sem-link')
            <h2 class="fs-20 fw-bolder mb-2">Confirme este computador pelo seu e-mail</h2>
            <p class="fs-13 text-muted mb-3">
                {{ $primeiroNome }}, você é Admin: você mesmo autoriza os seus computadores, por um link
                enviado para <strong>{{ $emailMascarado }}</strong>.
            </p>
            @if($autorizacao === null)
                <div class="alert alert-warning fs-13 mb-3" role="status">
                    <strong>Você já tem pedidos abertos em outros computadores.</strong>
                    O link de cada e-mail vale só para o computador onde foi pedido. Para usar este, peça um link para ele.
                </div>
            @endif
            <form action="{{ route('computador.autorizacao.reenviar') }}" method="POST" class="w-100">
                @csrf
                <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Enviando...">
                    <i class="feather-mail me-2" aria-hidden="true"></i>Enviar link para este computador
                </button>
            </form>

        @else
            <h2 class="fs-20 fw-bolder mb-2">Confirme este computador pelo seu e-mail</h2>
            <p class="fs-13 text-muted mb-3">
                {{ $primeiroNome }}, você é Admin: você mesmo autoriza os seus computadores.
                Enviamos um link para <strong>{{ $emailMascarado }}</strong>.
            </p>
            <div class="alert alert-info fs-13 mb-3" role="status">
                <strong>Pode abrir o e-mail no celular.</strong> Assim que você clicar no link, este computador entra sozinho.
                O link vale por 30 minutos e funciona uma vez só.
            </div>
            <div class="text-center mb-3">
                <div class="spinner-border text-primary" role="status" aria-hidden="true"></div>
            </div>
            <form action="{{ route('computador.autorizacao.reenviar') }}" method="POST" class="w-100">
                @csrf
                <button type="submit" class="btn btn-light w-100" data-texto-carregando="Enviando...">
                    <i class="feather-mail me-2" aria-hidden="true"></i>Reenviar e-mail
                </button>
            </form>
            <a href="{{ route('computador.autorizacao') }}" class="btn btn-light w-100 mt-3" data-verificar-agora>
                <i class="feather-refresh-cw me-2" aria-hidden="true"></i>Verificar agora
            </a>
            <p class="fs-12 text-muted mt-3 mb-0" data-aviso-consulta hidden></p>
        @endif

        <form action="{{ route('logout') }}" method="POST" class="mt-3">
            @csrf
            <button type="submit" class="btn btn-light w-100"><i class="feather-log-out me-2" aria-hidden="true"></i>Sair</button>
        </form>
    </div>
@endsection

@push('js')
    @vite('resources/js/computador-autorizacao.js')
@endpush
