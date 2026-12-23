@extends('layouts.auth')

@section('titulo', 'Crie uma senha nova - Meu Negócio')
@section('sem-voltar-ao-site', '1')
@section('etiqueta', 'Hora de criar uma senha nova')

@section('painel')
    <h2>Hora de criar uma senha nova.</h2>
    <x-entrada.recado titulo="Dica">Uma frase curta com um número é fácil de lembrar e difícil de adivinhar.</x-entrada.recado>
@endsection

{{--
    Troca de senha obrigatoria (spec 2026-12-21, 8.4): o `exigir.troca.senha` traz aqui quem precisa
    trocar; a faixa de aviso traz quem quer trocar antes. Sem o menu do sistema: na troca obrigatoria
    a unica saida e "Sair do sistema"; na antecipada (opcional) ha tambem "Voltar ao sistema". A lista
    de regras acende conforme a pessoa digita (script com nonce, abaixo); sem JS, ela e so o texto das
    regras e o servidor confere tudo de novo.
--}}
@section('content')
    <h1 class="mn-entrada-titulo">Crie uma senha nova</h1>
    <p class="mn-entrada-sub">{{ $texto }}</p>

    <form action="{{ route('senha.trocar.salvar') }}" method="POST" data-troca-de-senha>
        @csrf

        <x-entrada.campo name="senha_atual" label="Senha atual" type="password" icone="cadeado" autocomplete="current-password" :mostrar="true" descricao="senha_atual-status" required autofocus>
            <div id="senha_atual-status" class="mn-entrada-nota" role="status" aria-live="polite">
                {{ \App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade::textoDasTentativasRestantes($restantes) }}
            </div>
            <div class="mn-entrada-nota">Não lembra a senha atual? Saia do sistema e use “Esqueci minha senha” na tela de entrada.</div>
        </x-entrada.campo>

        <x-entrada.campo name="password" label="Senha nova" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" descricao="regras-da-senha" minlength="10" required />
        <x-entrada.campo name="password_confirmation" label="Repita a senha nova" type="password" icone="cadeado" autocomplete="new-password" :mostrar="true" descricao="regras-da-senha" required />

        {{-- Mesmo visual das regras do cadastro (.mn-regras); as quatro acendem pelo script abaixo. --}}
        <ul class="mn-regras" id="regras-da-senha" aria-live="polite">
            <li data-regra="tamanho">Pelo menos 10 caracteres</li>
            <li data-regra="mistura">Letras e números</li>
            <li data-regra="iguais">As duas senhas novas iguais</li>
            <li data-regra="diferente">Diferente da senha atual</li>
        </ul>

        <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Salvando...">Salvar senha nova</button>
    </form>

    <x-entrada.saida>
        @if($opcional ?? false)
            {{-- Troca antecipada (pela faixa): opcional, entao quem desistir volta por um botao. --}}
            <a href="{{ route('dashboard') }}" class="btn btn-light w-100"><i class="feather-arrow-left" aria-hidden="true"></i>Voltar ao sistema</a>
        @endif
        <form action="{{ route('logout') }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-light w-100"><i class="feather-log-out" aria-hidden="true"></i>Sair do sistema</button>
        </form>
    </x-entrada.saida>
@endsection

@push('js')
<script @nonce>
    (() => {
        const form = document.querySelector('[data-troca-de-senha]');
        if (!form) return;

        const campo = (nome) => form.querySelector(`[name="${nome}"]`);
        const regras = {
            tamanho: (nova) => nova.length >= 10,
            mistura: (nova) => /\p{L}/u.test(nova) && /\d/.test(nova),
            iguais: (nova, repetida) => nova !== '' && nova === repetida,
            diferente: (nova, repetida, atual) => nova !== '' && nova !== atual,
        };

        const conferir = () => {
            const nova = campo('password').value;
            const repetida = campo('password_confirmation').value;
            const atual = campo('senha_atual').value;
            form.querySelectorAll('[data-regra]').forEach((item) => {
                item.classList.toggle('ok', regras[item.dataset.regra](nova, repetida, atual));
            });
        };

        ['senha_atual', 'password', 'password_confirmation'].forEach((nome) => campo(nome)?.addEventListener('input', conferir));
    })();
</script>
@endpush
