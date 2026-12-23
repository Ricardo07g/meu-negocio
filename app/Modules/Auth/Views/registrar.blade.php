@extends('layouts.auth')

@section('titulo', 'Criar conta - Meu Negócio')
@section('etiqueta', 'Comece com 15 dias do Pro grátis')

@section('painel')
    <h2>Comece hoje, com 15 dias do Pro grátis.</h2>
    <x-entrada.lista titulo="O que vem na conta" :itens="['Agenda, vendas e caixa do dia', 'Financeiro e estoque', 'Análise da carteira por IA', 'Controle de quem acessa']" />
    <x-entrada.recado titulo="Sem cartão de crédito">Quando o teste acabar, a conta continua no plano Grátis, sem apagar nada.</x-entrada.recado>
@endsection

@section('content')
    <h1 class="mn-entrada-titulo">Crie sua conta grátis</h1>
    <p class="mn-entrada-sub">Leva um minuto. A conta já começa com 15 dias do plano Pro.</p>

    <form action="{{ route('registrar') }}" method="POST">
        @csrf
        <x-entrada.campo name="nome" label="Seu nome" icone="pessoa" autocomplete="name" required autofocus />
        <x-entrada.campo name="empresa" label="Nome do seu negócio" icone="loja" autocomplete="organization" required />
        <x-entrada.campo name="email" label="E-mail" type="email" icone="envelope" autocomplete="email" required />
        <x-entrada.campo name="password" label="Crie uma senha" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" descricao="regras-da-senha" minlength="10" required />
        <x-entrada.regras-senha id="regras-da-senha" campo="password" />
        <x-entrada.campo name="password_confirmation" label="Repita a senha" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" minlength="10" required />
        <x-guarda-bot::protecao />
        <button type="submit" class="btn btn-lg btn-primary w-100">Criar minha conta</button>
    </form>

    <div class="mn-entrada-pilha">
        <a href="{{ route('login') }}" class="btn mn-btn-suave">Já tenho conta</a>
    </div>

    <x-entrada.saida>
        <a href="{{ route('home') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar ao site</a>
    </x-entrada.saida>
@endsection
