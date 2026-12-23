<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Meu Negócio — Agenda, vendas e caixa para clínicas, salões e autônomos</title>
    <meta name="description" content="Agenda, vendas, financeiro, caixa e estoque integrados num só lugar. Sistema de gestão para clínicas, salões, massoterapia e profissionais autônomos.">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    {{-- Com JS, as secoes entram suaves e as abas do "Por dentro" funcionam; sem JS, tudo fica visivel. --}}
    <script @nonce>document.documentElement.classList.add('js');</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500..800&family=Hanken+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
    {{-- Cores e fontes: a mesma fonte unica das telas de entrada; o @theme do landing.css aponta para ela. --}}
    <link rel="stylesheet" href="{{ asset('css/mn-tokens.css') }}?v={{ filemtime(public_path('css/mn-tokens.css')) }}">
    @vite(['resources/css/landing.css', 'resources/js/landing.js'])
</head>

{{--
    Pagina inicial (spec 2026-12-23-visual-novo-telas-publicas-design.md, secao 6), uma parte por
    secao em resources/views/landing/. `$planos` (PaginaInicialController) tem Gratis e Pro por slug,
    ou vem vazia: entao a secao de planos e a pergunta sobre o numero de pessoas somem.
--}}
<body class="antialiased">
    @include('landing._cabecalho')

    <main>
        <div class="mn-malha">
            @include('landing._topo')
            @include('landing._para-quem')
        </div>
        @include('landing._recursos')
        @include('landing._por-dentro')
        @include('landing._como-funciona')
        @include('landing._controle-de-acesso')
        @include('landing._planos')
        @include('landing._duvidas')
        @include('landing._chamada')
    </main>

    @include('landing._rodape')
</body>

</html>
