@extends('layouts.auth')

@section('titulo', 'Autorizar computador - Meu Negócio')
@section('sem-voltar-ao-site', '1')

{{--
    Link do e-mail do Admin (spec 2026-12-22, 8.6): `confirmar` (GET — so mostra o pedido e o botao),
    `pronto` (o POST aprovou) e `invalido` (vencido, usado, adulterado ou ja decidido — uma frase so,
    sem dizer qual). Publica: sem menu, sem login. O POST leva a armadilha do GuardaBot.
--}}
@section('content')
    @if($estado === 'confirmar')
        <h2 class="fs-20 fw-bolder mb-2">Autorizar este computador?</h2>
        <p class="fs-13 text-muted mb-3">
            Alguém entrou com a sua senha em um computador novo e pediu para autorizá-lo.
            Se foi você, confirme abaixo: o computador onde você pediu entra sozinho.
        </p>
        <ul class="list-unstyled fs-13 mb-4">
            <li><strong>Quando:</strong> {{ $quando->format('d/m/Y') }} às {{ $quando->format('H:i') }}</li>
            <li><strong>Computador:</strong> @if($pedido->nome)“{{ $pedido->nome }}” · @endif{{ $pedido->navegador }}</li>
        </ul>
        <form action="{{ $acao }}" method="POST" class="w-100">
            @csrf
            <x-guarda-bot::armadilha />
            <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Autorizando...">
                <i class="feather-check me-2" aria-hidden="true"></i>Autorizar este computador
            </button>
        </form>
        <div class="alert alert-danger fs-13 mt-4 mb-0" role="note">
            <strong>Não foi você?</strong> Não autorize. Alguém tem a sua senha: troque-a agora em Meu Perfil.
        </div>

    @elseif($estado === 'pronto')
        <div class="text-center">
            <i class="feather-check-circle text-success" style="font-size: 48px;" aria-hidden="true"></i>
            <h2 class="fs-20 fw-bolder mt-3 mb-2">Computador autorizado</h2>
            <p class="fs-13 text-muted mb-0">Pronto. Pode voltar ao computador: ele entra sozinho.</p>
        </div>

    @else
        <h2 class="fs-20 fw-bolder mb-2">Link inválido</h2>
        <p class="fs-13 text-muted mb-0">Este link não vale mais. Peça um link novo na tela do computador.</p>
    @endif
@endsection
