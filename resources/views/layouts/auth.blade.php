<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="utf-8">
    <meta http-equiv="x-ua-compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Modo "a cada download": a confirmacao emitiu a passagem e o mn-admin.js baixa o arquivo uma
         vez, sem a pessoa sair da tela. A URL vem do controller ja conferida como do proprio site. --}}
    @if(session('download_automatico'))
    <meta name="download-automatico" content="{{ session('download_automatico') }}">
    @endif
    <title>@yield('titulo', 'Meu Negócio')</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('assets/images/favicon.ico') }}">
    {{-- Bootstrap e o tema continuam: as pecas compartilhadas com o painel (codigo de 6 digitos,
         "Precisa de ajuda?", spinner, validacao) dependem deles. O visual novo e a camada
         mn-entrada.css, carregada por ultimo (spec 2026-12-23, secao 4). --}}
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/bootstrap.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/vendors/css/vendors.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/theme.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tipografia.css') }}?v={{ filemtime(public_path('css/mn-tipografia.css')) }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500..800&family=Hanken+Grotesk:wght@400;500;600;700&display=swap">
    {{-- Cores, fontes e medidas do visual novo moram SO em mn-tokens.css; a camada usa var(--mn-*). --}}
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tokens.css') }}?v={{ filemtime(public_path('css/mn-tokens.css')) }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-entrada.css') }}?v={{ filemtime(public_path('css/mn-entrada.css')) }}">
</head>

<body class="mn-entrada">
    {{-- Telas de quem ja entrou e precisa concluir algo (troca de senha obrigatoria, computador
         autorizado) e o link publico do e-mail do computador tiram o link do logo: para elas, a
         saida e a da propria tela. --}}
    @php($comVoltarAoSite = ! \Illuminate\Support\Facades\View::hasSection('sem-voltar-ao-site'))
    <main class="mn-entrada-tela">
        {{-- Computador: painel azul da marca, com o recado de cada tela (@section('painel')). --}}
        <aside class="mn-entrada-painel" aria-label="Meu Negócio">
            @if($comVoltarAoSite)
            <a href="{{ route('home') }}" class="mn-entrada-marca" aria-label="Meu Negócio: ir para a página inicial">
            @else
            <span class="mn-entrada-marca">
            @endif
                <svg width="34" height="34" viewBox="0 0 48 48" fill="none" aria-hidden="true" focusable="false">
                    <rect width="48" height="48" rx="13" fill="currentColor" fill-opacity=".16"/>
                    <g stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 34 L9 14 L16 26 L23 14 L23 34"/>
                        <path d="M27 34 L27 14 L39 34 L39 14"/>
                    </g>
                </svg>
                <span>Meu Negócio</span>
            @if($comVoltarAoSite)
            </a>
            @else
            </span>
            @endif
            @yield('painel')
        </aside>

        <div class="mn-entrada-lado">
            {{-- Celular: so o logo no alto; o painel some. --}}
            <header class="mn-entrada-topo">
                @if($comVoltarAoSite)
                <a href="{{ route('home') }}" class="mn-entrada-marca" aria-label="Meu Negócio: ir para a página inicial">
                @else
                <span class="mn-entrada-marca">
                @endif
                    @include('partials.logo-mark', ['size' => 34])
                    <span>Meu Negócio</span>
                @if($comVoltarAoSite)
                </a>
                @else
                </span>
                @endif
            </header>

            <div class="mn-entrada-cartao">
                @if(\Illuminate\Support\Facades\View::hasSection('etiqueta'))
                <span class="mn-entrada-etiqueta"><span aria-hidden="true"></span>@yield('etiqueta')</span>
                @endif

                {{-- Flash das telas de autenticacao. Mora no layout porque o destino da mensagem nem
                     sempre e a tela que a criou: a redefinicao de senha termina com um redirect para o
                     login, e o login nao renderizava flash nenhum — a senha era trocada e o usuario
                     caia numa tela muda, sem saber se tinha dado certo. --}}
                @if(session('sucesso'))
                    <div class="alert alert-success" role="alert">
                        {{ session('sucesso') }}
                        @if(session('download_automatico'))
                        {{-- Sem JS, ou se o download nao comecar sozinho: o mesmo arquivo pelo botao. Quando o
                             mn-admin.js baixa sozinho, troca o botao pelo aviso (a passagem ja foi usada). --}}
                        <div class="mt-2" data-download-automatico-botao>
                            <a href="{{ session('download_automatico') }}" class="btn btn-primary"><i class="feather-download me-2"></i>Baixar o arquivo</a>
                        </div>
                        @endif
                    </div>
                @endif

                @if(session('erro'))
                    <div class="alert alert-danger" role="alert">
                        {{ session('erro') }}
                    </div>
                @endif

                @yield('content')
            </div>
        </div>
    </main>

    <script src="{{ asset('assets/vendors/js/vendors.min.js') }}"></script>
    <script src="{{ asset('assets/js/bootstrap.min.js') }}"></script>
    <script src="{{ asset('assets/js/common-init.min.js') }}"></script>
    <script src="{{ asset('js/mn-admin.js') }}?v={{ filemtime(public_path('js/mn-admin.js')) }}"></script>
    <script src="{{ asset('js/mn-entrada.js') }}?v={{ filemtime(public_path('js/mn-entrada.js')) }}"></script>
    @stack('js')
</body>

</html>
