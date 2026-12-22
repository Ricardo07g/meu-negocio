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
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/bootstrap.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/vendors/css/vendors.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/theme.min.css') }}">
    {{-- Escala de texto legivel, a mesma do painel: login e troca de senha sao telas que todo mundo ve. --}}
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tipografia.css') }}?v={{ filemtime(public_path('css/mn-tipografia.css')) }}">
</head>

<body>
    {{-- Telas de quem ja entrou e precisa concluir algo (a troca de senha obrigatoria) escondem o
         "Voltar ao site" (e o link do logo): para elas, a unica saida e "Sair do sistema". --}}
    @php($comVoltarAoSite = ! \Illuminate\Support\Facades\View::hasSection('sem-voltar-ao-site'))
    @if($comVoltarAoSite)
    <a href="{{ route('home') }}" class="position-absolute top-0 start-0 m-4 d-inline-flex align-items-center gap-2 text-muted fs-13 fw-medium text-decoration-none" style="z-index:10;">
        <i class="feather-arrow-left"></i> Voltar ao site
    </a>
    @endif
    <main class="auth-minimal-wrapper">
        <div class="auth-minimal-inner">
            <div class="minimal-card-wrapper">
                <div class="card mb-4 mt-5 mx-4 mx-sm-0 position-relative">
                    @if($comVoltarAoSite)
                    <a href="{{ route('home') }}" class="position-absolute translate-middle top-0 start-50 shadow-lg d-inline-block" style="border-radius:14px;line-height:0;" title="Voltar ao site" aria-label="Voltar para a página inicial">
                        @include('partials.logo-mark', ['size' => 52])
                    </a>
                    @else
                    <span class="position-absolute translate-middle top-0 start-50 shadow-lg d-inline-block" style="border-radius:14px;line-height:0;" aria-hidden="true">
                        @include('partials.logo-mark', ['size' => 52])
                    </span>
                    @endif
                    {{-- pt-5 no celular: o logo invade o topo do card e cobria titulo longo e flash. --}}
                    <div class="card-body pt-5 p-sm-5">
                        {{-- Flash das telas de autenticacao. Mora no layout porque o
                             destino da mensagem nem sempre e a tela que a criou: a
                             redefinicao de senha termina com um redirect para o
                             login, e o login nao renderizava flash nenhum — a senha
                             era trocada e o usuario caia numa tela muda, sem saber
                             se tinha dado certo. --}}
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
            </div>
        </div>
    </main>

    <script src="{{ asset('assets/vendors/js/vendors.min.js') }}"></script>
    <script src="{{ asset('assets/js/bootstrap.min.js') }}"></script>
    <script src="{{ asset('assets/js/common-init.min.js') }}"></script>
    <script src="{{ asset('js/mn-admin.js') }}?v={{ filemtime(public_path('js/mn-admin.js')) }}"></script>
    @stack('js')
</body>

</html>
