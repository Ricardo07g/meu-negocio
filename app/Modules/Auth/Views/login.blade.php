@extends('layouts.auth')

@section('titulo', 'Login - Meu Negócio')
@section('etiqueta', 'Agenda, vendas e caixa num lugar só')

@section('painel')
    <h2>Sua agenda, suas vendas e seu caixa num lugar só.</h2>
    <x-entrada.lista titulo="No dia a dia" :itens="['Agenda por profissional', 'Financeiro, caixa e estoque integrados', 'Várias unidades, uma conta']" />
    <x-entrada.lista titulo="Controle de acesso" :itens="['Código do celular para entrar', 'Só computadores que você autorizou', 'Cada pessoa vê só o que o perfil permite']" />
    <x-entrada.recado titulo="Quem decide o acesso é você">O administrador escolhe quem entra, de qual computador e com quais permissões.</x-entrada.recado>
@endsection

@section('content')
    <h1 class="mn-entrada-titulo">Que bom te ver de novo</h1>
    <p class="mn-entrada-sub">Entre para ver sua agenda e o caixa do dia.</p>

    <form action="{{ route('login') }}" method="POST">
        @csrf
        <x-entrada.campo name="email" label="E-mail" type="email" icone="envelope" autocomplete="username" required autofocus />
        <x-entrada.campo name="password" label="Senha" type="password" icone="cadeado" autocomplete="current-password" :mostrar="true" required />
        <x-guarda-bot::protecao />
        <button type="submit" class="btn btn-lg btn-primary w-100">Entrar</button>
    </form>

    <div class="mn-entrada-dupla">
        <a href="{{ route('senha.solicitar') }}" class="btn mn-btn-suave">Esqueci minha senha</a>
        <a href="{{ route('registrar') }}" class="btn mn-btn-suave">Criar conta grátis</a>
    </div>

    <x-entrada.saida>
        <a href="{{ route('home') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar ao site</a>
    </x-entrada.saida>
@endsection
