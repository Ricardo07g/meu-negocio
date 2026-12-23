@extends('layouts.auth')

@section('titulo', 'Verificação em duas etapas - Meu Negócio')
@section('etiqueta', 'Falta só o código do celular')

@section('painel')
    <h2>Falta só o código do celular.</h2>
    <x-entrada.passos :atual="2" :passos="['Abra o aplicativo autenticador', 'Procure Meu Negócio', 'Digite os 6 números']" />
    <x-entrada.recado titulo="O código muda a cada 30 segundos">Se não der tempo, espere o próximo e digite de novo.</x-entrada.recado>
@endsection

@section('content')
    <h1 class="mn-entrada-titulo">Verificação em duas etapas</h1>
    <p class="mn-entrada-sub"><strong>Confirme que é você.</strong> Abra o aplicativo autenticador no seu celular e digite o código de 6 dígitos do <strong>Meu Negócio</strong>.</p>

    {{-- <x-codigo-verificacao> e <x-ajuda-codigo> sao os mesmos do painel (textos fixos na spec
         2026-12-20-codigo-2fa-e-exportacao-design.md): so o que esta em volta muda aqui. --}}
    <form action="{{ route('login.dois-fatores') }}" method="POST">
        @csrf
        <div class="mb-4">
            <x-codigo-verificacao name="codigo" :restantes="$restantes" :erro="$errors->first('codigo')" />
        </div>
        <x-guarda-bot::armadilha />
        {{-- Sem JS este botao envia; com JS o componente o esconde e envia sozinho no 6o digito. --}}
        <button type="submit" class="btn btn-lg btn-primary w-100" data-codigo-enviar>Verificar</button>
    </form>

    <div class="mt-4">
        <x-ajuda-codigo :admin="$admin" :chamando="$chamando" :acao="route('login.dois-fatores')" campo="codigo_recuperacao" rotulo-botao="Entrar com o código de recuperação"
                        :erro="$errors->first('codigo_recuperacao')">
            <x-guarda-bot::armadilha />
        </x-ajuda-codigo>
    </div>

    <x-entrada.saida>
        <a href="{{ route('login') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar para o login</a>
    </x-entrada.saida>
@endsection
