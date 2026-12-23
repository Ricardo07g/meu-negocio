@extends('layouts.auth')

@section('titulo', 'Confirme seu e-mail - Meu Negócio')
@section('etiqueta', 'Falta só um passo')

@section('painel')
    <h2>Falta só um passo.</h2>
    <x-entrada.passos :atual="1" :passos="['Criar a conta', 'Confirmar o e-mail', 'Começar a usar']" />
    <x-entrada.recado titulo="Por que confirmar?">Assim, se você esquecer a senha, o link de recuperação chega no lugar certo.</x-entrada.recado>
@endsection

@section('content')
    <div class="mn-entrada-envelope" aria-hidden="true">
        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
    </div>
    <h1 class="mn-entrada-titulo">Confirme seu e-mail</h1>
    <p class="mn-entrada-sub">
        Enviamos um link de confirmação para <strong class="mn-quebra">{{ $email }}</strong>.
        Abra sua caixa de entrada e clique no botão do e-mail para liberar o acesso.
    </p>

    <div class="mn-entrada-dica">
        <i class="feather-info" aria-hidden="true"></i>
        <span>Não chegou em alguns minutos? Procure na caixa de <strong>spam</strong> ou <strong>lixo eletrônico</strong>, ou peça um novo link.</span>
    </div>

    {{-- O flash e do layout (layouts/auth). --}}

    <form action="{{ route('verificacao.reenviar') }}" method="POST" class="mt-4">
        @csrf
        <button type="submit" class="btn btn-lg btn-primary w-100">Reenviar link de confirmação</button>
    </form>

    <x-entrada.saida>
        <form action="{{ route('logout') }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-light w-100"><i class="feather-log-out" aria-hidden="true"></i>Sair e entrar com outra conta</button>
        </form>
    </x-entrada.saida>
@endsection
