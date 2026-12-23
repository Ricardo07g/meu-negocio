{{--
    Layout das paginas de erro (404, 403, 419, 500...) no visual novo, direcao C (escolhida pelo
    dono em 2026-12-23): numero grande em degrade ao lado do titulo; no celular, tudo no centro.
    As views do Laravel (401, 404, 500...) e as nossas 4xx/5xx estendem esta e so dizem o codigo;
    o texto e os botoes vem de App\Support\PaginaDeErro. Sem script nenhum e sem consultar o banco
    ou a pessoa logada: a do 500 precisa abrir com o sistema quebrado. Cores e medidas so de
    mn-tokens.css (camada css/mn-erro.css).
--}}
@php
    $codigo = (int) trim($__env->yieldContent('code')) ?: (isset($exception) ? $exception->getStatusCode() : 500);
    $pagina = \App\Support\PaginaDeErro::montar($codigo, isset($exception) ? $exception->getMessage() : null, request());
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $pagina['titulo'] }} · {{ config('app.name') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500..800&family=Hanken+Grotesk:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tokens.css') }}?v={{ filemtime(public_path('css/mn-tokens.css')) }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-erro.css') }}?v={{ filemtime(public_path('css/mn-erro.css')) }}">
</head>
<body class="mn-erro">
    <header class="mn-erro-topo">
        <span class="mn-erro-marca">
            @include('partials.logo-mark', ['size' => 34])
            <span>Meu Negócio</span>
        </span>
    </header>

    <main class="mn-erro-meio" data-pagina-erro="{{ $codigo }}">
        <p class="mn-erro-numero" aria-hidden="true" data-erro-numero>{{ $codigo }}</p>

        <div class="mn-erro-texto">
            <p class="mn-erro-so-leitor">Erro {{ $codigo }}</p>
            <h1 class="mn-erro-titulo">{{ $pagina['titulo'] }}</h1>
            <p class="mn-erro-explicacao">{{ $pagina['explicacao'] }}</p>

            <div class="mn-erro-botoes">
                @foreach ($pagina['botoes'] as $botao)
                <a href="{{ $botao['href'] }}" class="mn-erro-botao{{ $loop->first ? ' mn-erro-botao-primario' : '' }}" data-erro-botao="{{ $botao['chave'] }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        @switch($botao['icone'])
                            @case('casa')
                                <path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>
                                @break
                            @case('volta')
                                <path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>
                                @break
                            @case('gira')
                                <path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 4v5h-5"/>
                                @break
                            @default
                                <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/>
                        @endswitch
                    </svg>
                    <span>{{ $botao['rotulo'] }}</span>
                </a>
                @endforeach
            </div>
        </div>
    </main>
</body>
</html>
