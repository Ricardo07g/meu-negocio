@extends('layouts.auth')

{{-- "Esqueci minha senha" fica no titulo da aba: e o nome do botao que trouxe a pessoa ate aqui. --}}
@section('titulo', 'Esqueci minha senha - Meu Negócio')
@section('etiqueta', 'Recuperar o acesso é rápido')

{{-- Dois estados. "Confira seu e-mail" vem do envio do formulario (flash `link_enviado`), igual
     exista ou nao a conta e tambem quando o envio falha (ADR-0020). Recarregar ou voltar aqui sem
     ter enviado mostra o formulario, com o ultimo e-mail digitado. --}}
@php($emailDigitado = (string) session('esqueci_senha.email', ''))

@section('painel')
    <x-entrada.painel-recuperacao :atual="session('link_enviado') ? 1 : 0" />
@endsection

@section('content')
    @if(session('link_enviado'))
        <div class="mn-entrada-envelope" aria-hidden="true">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
        </div>
        <h1 class="mn-entrada-titulo">Confira seu e-mail</h1>
        <p class="mn-entrada-sub">Se existir uma conta com <strong class="mn-quebra">{{ $emailDigitado }}</strong>, enviamos para ela um link para criar uma senha nova. O link vale por 60 minutos.</p>

        <div class="mn-entrada-dica">
            <i class="feather-info" aria-hidden="true"></i>
            <span>Não chegou em alguns minutos? Procure na caixa de <strong>spam</strong> ou <strong>lixo eletrônico</strong>.</span>
        </div>

        <div class="mn-entrada-pilha mt-4">
            <a href="{{ route('login') }}" class="btn btn-lg btn-primary w-100">Voltar para o login</a>
            <a href="{{ route('senha.solicitar') }}" class="btn mn-btn-suave">Enviar o link de novo</a>
        </div>
    @else
        <h1 class="mn-entrada-titulo">Esqueceu a senha?</h1>
        <p class="mn-entrada-sub">Sem problema. Digite o e-mail da sua conta e enviaremos um link para você criar uma senha nova.</p>

        <form action="{{ route('senha.solicitar.enviar') }}" method="POST">
            @csrf
            <x-entrada.campo name="email" label="E-mail da sua conta" type="email" icone="envelope" autocomplete="email" :value="old('email', $emailDigitado ?: null)" required autofocus />
            <x-guarda-bot::protecao />
            <button type="submit" class="btn btn-lg btn-primary w-100">Enviar o link</button>
        </form>

        <x-entrada.saida>
            <a href="{{ route('login') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar para o login</a>
        </x-entrada.saida>
    @endif
@endsection
