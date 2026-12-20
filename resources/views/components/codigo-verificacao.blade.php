{{--
    Codigo de 6 digitos em 6 espacos (spec 2026-12-20). Um unico <input> real por baixo (leitor de
    tela, colar e preenchimento automatico do aparelho continuam funcionando); as 6 caixas sao so
    desenho (aria-hidden). O JS (resources/js/codigo-verificacao.js) preenche as caixas, envia o
    formulario ao completar e treme no erro. Sem JS, o campo continua valendo e o botao com
    `data-codigo-enviar` do formulario continua visivel.

    @props: name, restantes (?int), erro (?string), exigeCampo (?id de outro campo que precisa estar
    preenchido antes do envio automatico, ex.: a senha), rotulo.
--}}
@props([
    'name' => 'codigo',
    'restantes' => null,
    'erro' => null,
    'exigeCampo' => null,
    'rotulo' => 'Código de 6 dígitos',
])

@php
    $idCampo = 'codigo-'.$name;
    $idStatus = $idCampo.'-status';
@endphp

<div class="codigo-verificacao" data-codigo-verificacao @if($exigeCampo) data-exige-campo="{{ $exigeCampo }}" @endif>
    <label for="{{ $idCampo }}" class="visually-hidden">{{ $rotulo }}</label>
    <div class="codigo-caixas">
        <input type="text" id="{{ $idCampo }}" name="{{ $name }}" class="codigo-campo"
               inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}"
               aria-describedby="{{ $idStatus }}" aria-invalid="{{ $erro ? 'true' : 'false' }}"
               autocapitalize="off" spellcheck="false" required>
        @for($i = 0; $i < 6; $i++)
            <span class="codigo-caixa" aria-hidden="true"></span>
        @endfor
    </div>
    <div id="{{ $idStatus }}" class="codigo-status" role="status" aria-live="polite">
        <span class="codigo-aviso text-danger" data-codigo-aviso>{{ $erro }}</span>
        <span class="codigo-restantes" data-codigo-restantes>@if($restantes !== null && $restantes > 0){{ $restantes === 1
            ? 'Resta 1 tentativa. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.'
            : 'Restam '.$restantes.' tentativas. Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.' }}@endif</span>
    </div>
</div>

@once
    <style>
        .codigo-verificacao { text-align: center; }
        .codigo-caixas { position: relative; display: inline-flex; gap: 10px; }
        .codigo-caixa {
            width: 48px; height: 56px; display: grid; place-items: center;
            border: 1.5px solid #cfd6e4; border-radius: 8px; background: #fff;
            font-size: 24px; font-weight: 600; line-height: 1;
            transition: border-color .12s, box-shadow .12s, background .12s;
        }
        .codigo-caixa.cheia { border-color: #9aa8c7; }
        .codigo-caixa.ativa { border-color: #3454d1; box-shadow: 0 0 0 3px rgba(52, 84, 209, .15); }
        .codigo-caixa.ativa:empty::after { content: ""; width: 2px; height: 26px; background: #3454d1; animation: codigo-pisca 1s steps(1) infinite; }
        .codigo-campo {
            position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0;
            border: 0; font-size: 16px; cursor: text; z-index: 1;
        }
        .codigo-verificacao.verificando .codigo-caixa { background: #f8fafc; border-color: #cbd5e1; color: #94a3b8; }
        .codigo-verificacao.erro .codigo-caixa { border-color: #ea4d4d; box-shadow: 0 0 0 3px rgba(234, 77, 77, .12); animation: codigo-tremor .35s; }
        .codigo-status { min-height: 40px; margin-top: 12px; font-size: 13px; line-height: 1.45; }
        .codigo-status span { display: block; }
        .codigo-restantes { color: #6b7385; }
        .codigo-aviso.info { color: #6b7385 !important; }
        @keyframes codigo-pisca { 50% { opacity: 0; } }
        @keyframes codigo-tremor { 20%, 60% { transform: translateX(-4px); } 40%, 80% { transform: translateX(4px); } }
        @media (max-width: 360px) { .codigo-caixa { width: 40px; height: 50px; } .codigo-caixas { gap: 6px; } }
        @media (prefers-reduced-motion: reduce) { .codigo-caixa { transition: none; animation: none !important; } }
    </style>
    @push('js')
        @vite('resources/js/codigo-verificacao.js')
    @endpush
@endonce
