@extends('layouts.auth')

@section('titulo', 'Criar senha nova - Meu Negócio')
@section('etiqueta', 'Recuperar o acesso é rápido')

@section('painel')
    <x-entrada.painel-recuperacao :atual="2" />
@endsection

@section('content')
    @php($conta = (string) old('email', $email))
    <h1 class="mn-entrada-titulo">Crie sua senha nova</h1>
    <p class="mn-entrada-sub">Escolha uma senha que você não use em outro lugar.</p>

    {{-- Link vencido, ja usado ou de outra conta: o broker devolve o erro no `email`, que aqui e
         so texto — entao o aviso vem no alto do cartao. --}}
    @error('email')
        <div class="alert alert-danger" role="alert">{{ $message }}</div>
    @enderror

    <div class="mn-entrada-faixa">
        <i class="feather-user" aria-hidden="true"></i>
        <span class="mn-quebra">Conta: <strong>{{ $conta }}</strong></span>
    </div>

    <form action="{{ route('senha.redefinir') }}" method="POST">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $conta }}">
        {{-- Para o gerenciador de senhas associar a senha nova a esta conta; sem name, nao e enviado. --}}
        <input type="text" value="{{ $conta }}" autocomplete="username" hidden>
        <x-entrada.campo name="password" label="Senha nova" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" descricao="regras-da-senha" minlength="10" required autofocus />
        <x-entrada.regras-senha id="regras-da-senha" campo="password" />
        <x-entrada.campo name="password_confirmation" label="Repita a senha nova" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" minlength="10" required />
        <x-guarda-bot::armadilha />
        <button type="submit" class="btn btn-lg btn-primary w-100">Salvar a senha nova</button>
    </form>

    <x-entrada.saida>
        <a href="{{ route('login') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar para o login</a>
    </x-entrada.saida>
@endsection
