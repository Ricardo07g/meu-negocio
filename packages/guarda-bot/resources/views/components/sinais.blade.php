{{--
    Sinais do navegador do GuardaBot: carrega o script do pacote, que prova que
    o JavaScript rodou e resume ambiente e interacao no envio do formulario
    (campo oculto) ou numa chamada AJAX (cabecalho, via window.GuardaBot.carga()).

    Nao renderiza nada com `sinais_navegador.modo` em `desligado`.

    CSP estrita: arquivo externo servido pela propria origem, com `defer`; nada
    de script inline nem atributo de evento. `@once`: uma tag por pagina, mesmo
    com varios formularios protegidos (a tela de 2FA tem dois).

    `data-desafio` e um carimbo vinculado a sessao, usado pelas chamadas sem
    formulario; no envio de formulario o script usa o carimbo da propria
    armadilha.
--}}
@if (\Ricardo07g\GuardaBot\Modo::de('sinais_navegador.modo') !== \Ricardo07g\GuardaBot\Modo::Desligado)
    @once
        <script src="{{ route('guarda-bot.sinais') }}?v={{ \Ricardo07g\GuardaBot\Http\Controllers\ScriptDosSinais::versao() }}"
                defer
                data-desafio="{{ app(\Ricardo07g\GuardaBot\Carimbo::class)->gerar() }}"
                data-campo="{{ config('guarda-bot.sinais_navegador.campo') }}"
                data-cabecalho="{{ config('guarda-bot.sinais_navegador.cabecalho') }}"
                data-campo-tempo="{{ config('guarda-bot.armadilha.campo_tempo') }}"></script>
    @endonce
@endif
