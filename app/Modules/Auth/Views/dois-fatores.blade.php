@extends('layouts.auth')

@section('titulo', 'Verificação em duas etapas - Meu Negócio')

@section('content')
    <h2 class="fs-20 fw-bolder mb-4">Verificação em duas etapas</h2>
    <h4 class="fs-13 fw-bold mb-2">Confirme que é você</h4>
    <p class="fs-12 fw-medium text-muted">Abra o aplicativo autenticador no seu celular e digite o código de 6 dígitos do <strong>Meu Negócio</strong>.</p>

    <form action="{{ route('login.dois-fatores') }}" method="POST" class="w-100 mt-4 pt-2">
        @csrf
        <div class="mb-4">
            <x-codigo-verificacao name="codigo" :restantes="$restantes" :erro="$errors->first('codigo')" />
        </div>
        <x-guarda-bot::armadilha />
        {{-- Sem JS este botao envia; com JS o componente o esconde e envia sozinho na 6a digito. --}}
        <button type="submit" class="btn btn-lg btn-primary w-100" data-codigo-enviar>Verificar</button>
    </form>

    <div class="mt-4">
        <x-ajuda-codigo :admin="$admin" :chamando="$chamando" :acao="route('login.dois-fatores')" campo="codigo_recuperacao"
                        rotulo-botao="Entrar com o código de recuperação" />
        @error('codigo_recuperacao')
            <div class="text-danger fs-12 mt-2">{{ $message }}</div>
        @enderror
    </div>

    <div class="mt-4">
        <a href="{{ route('login') }}" class="btn btn-light w-100"><i class="feather-arrow-left me-2"></i>Voltar para o login</a>
    </div>
@endsection
