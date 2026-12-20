{{--
    Codigo de 6 digitos em 6 espacos (spec 2026-12-20). Um unico <input> real por baixo (leitor de
    tela, colar e preenchimento automatico do aparelho continuam funcionando); as 6 caixas sao so
    desenho (aria-hidden). O JS (resources/js/codigo-verificacao.js) preenche as caixas, envia o
    formulario ao completar e treme no erro. Sem JS, o campo continua visivel como texto normal
    e o botao com `data-codigo-enviar` do formulario continua visivel. Estilos: resources/css/codigo-verificacao.css
    (importado pelo JS, vale so com a classe `codigo-ativo` que o JS poe na raiz).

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
    @push('js')
        @vite('resources/js/codigo-verificacao.js')
    @endpush
@endonce
