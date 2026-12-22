@extends('layouts.auth')

@section('titulo', 'Crie uma senha nova - Meu Negócio')
@section('sem-voltar-ao-site', '1')

{{--
    Troca de senha obrigatoria (spec 2026-12-21, 8.4): o `exigir.troca.senha` traz aqui quem precisa
    trocar; a faixa de aviso traz quem quer trocar antes. Sem o menu do sistema: na troca obrigatoria
    a unica saida e "Sair do sistema"; na antecipada (opcional) ha tambem "Voltar ao sistema". A lista
    de regras acende conforme a pessoa digita (script com nonce, abaixo); sem JS, ela e so o texto das
    regras e o servidor confere tudo de novo.
--}}
@section('content')
    @php
        $erroAtual = $errors->first('senha_atual');
        $erroNova = $errors->first('password');
    @endphp

    <h2 class="fs-20 fw-bolder mb-2">Crie uma senha nova</h2>
    <p class="fs-13 text-muted mb-4">{{ $texto }}</p>

    <form action="{{ route('senha.trocar.salvar') }}" method="POST" class="w-100" data-troca-de-senha>
        @csrf

        <div class="mb-3">
            <label for="senha_atual" class="form-label fw-semibold">Senha atual</label>
            <input type="password" id="senha_atual" name="senha_atual" autocomplete="current-password" required autofocus
                   class="form-control @if($erroAtual) is-invalid @endif"
                   aria-describedby="{{ $erroAtual ? 'senha_atual-erro senha_atual-status' : 'senha_atual-status' }}" @if($erroAtual) aria-invalid="true" @endif>
            @if($erroAtual) <div id="senha_atual-erro" class="invalid-feedback">{{ $erroAtual }}</div> @endif
            <div id="senha_atual-status" class="fs-12 text-muted mt-1" role="status" aria-live="polite">
                {{ \App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade::textoDasTentativasRestantes($restantes) }}
            </div>
            <div class="fs-12 text-muted mt-1">Não lembra a senha atual? Saia do sistema e use “Esqueci minha senha” na tela de entrada.</div>
        </div>

        <div class="mb-3">
            <label for="password" class="form-label fw-semibold">Senha nova</label>
            <input type="password" id="password" name="password" autocomplete="new-password" required minlength="10"
                   class="form-control @if($erroNova) is-invalid @endif"
                   aria-describedby="{{ $erroNova ? 'password-erro regras-da-senha' : 'regras-da-senha' }}" @if($erroNova) aria-invalid="true" @endif>
            @if($erroNova) <div id="password-erro" class="invalid-feedback">{{ $erroNova }}</div> @endif
        </div>

        <div class="mb-3">
            <label for="password_confirmation" class="form-label fw-semibold">Repita a senha nova</label>
            <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required
                   class="form-control" aria-describedby="regras-da-senha">
        </div>

        <ul class="list-unstyled fs-12 text-muted mb-4 troca-regras" id="regras-da-senha">
            <li data-regra="tamanho">Pelo menos 10 caracteres</li>
            <li data-regra="mistura">Letras e números</li>
            <li data-regra="iguais">As duas senhas novas iguais</li>
            <li data-regra="diferente">Diferente da senha atual</li>
        </ul>

        <button type="submit" class="btn btn-lg btn-primary w-100" data-texto-carregando="Salvando...">Salvar senha nova</button>
    </form>

    @if($opcional ?? false)
        {{-- Troca antecipada (pela faixa): opcional, entao quem desistir volta por um botao. --}}
        <a href="{{ route('dashboard') }}" class="btn btn-light w-100 mt-3"><i class="feather-arrow-left me-2" aria-hidden="true"></i>Voltar ao sistema</a>
    @endif

    <form action="{{ route('logout') }}" method="POST" class="mt-3">
        @csrf
        <button type="submit" class="btn btn-light w-100"><i class="feather-log-out me-2" aria-hidden="true"></i>Sair do sistema</button>
    </form>
@endsection

@push('js')
<style>
    .troca-regras li::before { content: "○"; display: inline-block; width: 1.25rem; }
    .troca-regras li.ok { color: #0f6b37; }
    .troca-regras li.ok::before { content: "✓"; }
    html.app-skin-dark .troca-regras li.ok { color: #47cd89; }
</style>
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
