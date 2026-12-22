<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="utf-8">
    <meta http-equiv="x-ua-compatible" content="IE=edge">
    {{-- viewport-fit=cover libera env(safe-area-inset-*), usado pela barra de acoes fixa no mobile --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Modo "a cada download": a confirmacao emitiu a passagem e o mn-admin.js baixa o arquivo uma
         vez, sem a pessoa sair da tela. A URL vem do controller ja conferida como do proprio site. --}}
    @if(session('download_automatico'))
    <meta name="download-automatico" content="{{ session('download_automatico') }}">
    @endif
    {{-- Tema escuro temporariamente DESATIVADO (deixar claro por padrao ate ajustar).
         Guard anti-flash original — reativar junto com o botao e o JS do toggle:
         <script @nonce>(function(){try{if(localStorage.getItem('app-skin-dark')==='app-skin-dark'){document.documentElement.classList.add('app-skin-dark');}}catch(e){}})();</script>
    --}}
    <title>@yield('titulo', 'Meu Negócio')</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('assets/images/favicon.ico') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/bootstrap.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/vendors/css/vendors.min.css') }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/vendors/css/sweetalert2.min.css') }}">
    @stack('css')
    <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/theme.min.css') }}">
    {{-- Estilos proprios do admin (vars de cor, ajustes do tema e a camada mobile).
         Depois do theme.min.css para sobrescrever o Duralux. --}}
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-admin.css') }}?v={{ filemtime(public_path('css/mn-admin.css')) }}">
</head>

<body>
@php
    // A licenca e da empresa em contexto, nao da rede: duas unidades da mesma rede
    // podem estar em planos diferentes, e a sidebar acompanha a troca de contexto.
    $empresaVigente = \App\Support\PlanoVigente::empresa();
    $planoVigente = $empresaVigente?->plano;

    // Erros de validacao: a lista no topo do conteudo e o SweetAlert "Revise os campos
    // destacados". Uma tela com lugar proprio para eles (ex.: a auditoria, na barra) define a
    // secao `erros-na-propria-tela` e fica sem os dois — senao a mesma mensagem apareceria tres
    // vezes.
    $mostrarErrosDoLayout = $errors->any() && ! \Illuminate\Support\Facades\View::hasSection('erros-na-propria-tela');
@endphp

    {{-- Sidebar Navigation --}}
    <nav class="nxl-navigation">
        <div class="navbar-wrapper">
            <div class="m-header">
                <a href="{{ route('dashboard') }}" class="b-brand mn-brand-link">
                    <span class="logo logo-lg mn-brand">
                        @include('partials.logo-mark', ['size' => 36])
                        <span class="mn-wordmark">Meu Negócio</span>
                    </span>
                    <span class="logo logo-sm mn-brand">
                        @include('partials.logo-mark', ['size' => 34])
                    </span>
                </a>
            </div>
            <div class="navbar-content">
                <ul class="nxl-navbar">
                    {{-- Dashboard --}}
                    <li class="nxl-item">
                        <a href="{{ route('dashboard') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-airplay"></i></span>
                            <span class="nxl-mtext">Início</span>
                        </a>
                    </li>

                    <li class="nxl-item nxl-caption">
                        <label>Cadastros</label>
                    </li>
                    {{-- Clientes --}}
                    @can('cliente.ver')
                    <li class="nxl-item">
                        <a href="{{ route('clientes.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-users"></i></span>
                            <span class="nxl-mtext">Clientes</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Carteira de clientes (segmentacao RFM; a leitura por IA e opcional) --}}
                    @can('cliente.ver')
                    <li class="nxl-item">
                        <a href="{{ route('clientes.carteira') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-pie-chart"></i></span>
                            <span class="nxl-mtext">Carteira</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Produtos --}}
                    @can('produto.ver')
                    <li class="nxl-item">
                        <a href="{{ route('produtos.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-package"></i></span>
                            <span class="nxl-mtext">Produtos</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Servicos --}}
                    @can('servico.ver')
                    <li class="nxl-item">
                        <a href="{{ route('servicos.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-briefcase"></i></span>
                            <span class="nxl-mtext">Serviços</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Vendas --}}
                    @can('agendamento.ver')
                    <li class="nxl-item">
                        <a href="{{ route('vendas.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-shopping-bag"></i></span>
                            <span class="nxl-mtext">Vendas</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Agendamentos --}}
                    <li class="nxl-item nxl-caption">
                        <label>Agendamentos</label>
                    </li>
                    @can('agendamento.ver')
                    <li class="nxl-item">
                        <a href="{{ route('agenda.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-calendar"></i></span>
                            <span class="nxl-mtext">Agenda</span>
                        </a>
                    </li>
                    @endcan

                    @if($planoVigente?->tem_financeiro)
                    <li class="nxl-item nxl-caption">
                        <label>Financeiro</label>
                    </li>
                    {{-- Pagamentos --}}
                    @can('pagamento.ver')
                    <li class="nxl-item">
                        <a href="{{ route('pagamentos.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-dollar-sign"></i></span>
                            <span class="nxl-mtext">Contas a Receber</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Despesas --}}
                    @can('despesa.ver')
                    <li class="nxl-item">
                        <a href="{{ route('despesas.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-trending-down"></i></span>
                            <span class="nxl-mtext">Contas a Pagar</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Caixa --}}
                    @can('financeiro.ver')
                    <li class="nxl-item">
                        <a href="{{ route('caixas.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-inbox"></i></span>
                            <span class="nxl-mtext">Caixa</span>
                        </a>
                    </li>
                    {{-- Recebimentos por periodo: a casa unica do "o que entrou, por forma"
                         (ADR-0011), inclusive cartao/pix que nao passam pela gaveta. --}}
                    <li class="nxl-item">
                        <a href="{{ route('caixas.recebimentos') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-download"></i></span>
                            <span class="nxl-mtext">Recebimentos</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Formas de Pagamento --}}
                    @can('forma_pagamento.ver')
                    <li class="nxl-item">
                        <a href="{{ route('formas-pagamento.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-credit-card"></i></span>
                            <span class="nxl-mtext">Formas de Pagamento</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Contas --}}
                    @can('conta.ver')
                    <li class="nxl-item">
                        <a href="{{ route('contas.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-briefcase"></i></span>
                            <span class="nxl-mtext">Contas</span>
                        </a>
                    </li>
                    @endcan
                    @endif

                    @if($planoVigente?->tem_estoque)
                    <li class="nxl-item nxl-caption">
                        <label>Estoque</label>
                    </li>
                    {{-- Movimentações de Estoque --}}
                    @can('movimento_estoque.ver')
                    <li class="nxl-item">
                        <a href="{{ route('movimentos-estoque.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-repeat"></i></span>
                            <span class="nxl-mtext">Movimentações</span>
                        </a>
                    </li>
                    @endcan
                    @endif

                    {{-- Cadastros auxiliares (submenu) --}}
                    @if(auth()->user()->can('produto.ver') || auth()->user()->can('categoria_despesa.ver'))
                    @php
                        $rotaAtiva = request()->routeIs('categorias-produto.*') || request()->routeIs('categorias-despesa.*');
                    @endphp
                    <li class="nxl-item nxl-hasmenu {{ $rotaAtiva ? 'active nxl-trigger' : '' }}">
                        <a href="#" class="nxl-link" role="button">
                            <span class="nxl-micon"><i class="feather-folder"></i></span>
                            <span class="nxl-mtext">Cadastros</span>
                            <span class="nxl-arrow"><i class="feather-chevron-right"></i></span>
                        </a>
                        <ul class="nxl-submenu" @if($rotaAtiva) style="display:block;" @endif>
                            @can('produto.ver')
                            <li class="nxl-item {{ request()->routeIs('categorias-produto.*') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('categorias-produto.index') }}">Categorias de Produto</a>
                            </li>
                            @endcan
                            @can('categoria_despesa.ver')
                            <li class="nxl-item {{ request()->routeIs('categorias-despesa.*') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('categorias-despesa.index') }}">Categorias de Despesa</a>
                            </li>
                            @endcan
                        </ul>
                    </li>
                    @endif

                    <li class="nxl-item nxl-caption">
                        <label>Administração</label>
                    </li>
                    {{-- Seguranca (submenu): configuracoes (so o Admin da rede), auditoria (so o Admin: traz
                         IP e navegador de toda a equipe) e perfis de acesso. Aparece para quem pode ver ao
                         menos um dos tres. Configuracoes marca o menu pelo nome EXATO da rota: a tela de
                         exportacao bloqueada (`seguranca.exportacao-exige-2fa`) serve a qualquer perfil e
                         nao pode abrir o menu do Admin (spec 8.7). --}}
                    @php
                        $podeConfigurarSeguranca = auth()->user()->can('configurarSeguranca', auth()->user()->rede);
                        $podeAuditoria = auth()->user()->can('viewAny', \App\Modules\Auditoria\Models\Atividade::class);
                        $podePerfis = auth()->user()->can('papel.ver');
                        $podeVerComputadores = auth()->user()->can('viewAny', \App\Modules\Seguranca\Models\AutorizacaoDeComputador::class);
                        $rotaAtiva = request()->routeIs('seguranca.configuracoes') || request()->routeIs('seguranca.computadores') || request()->routeIs('auditoria.*') || request()->routeIs('perfis-acesso.*');
                    @endphp
                    @if($podeConfigurarSeguranca || $podeAuditoria || $podePerfis)
                    <li class="nxl-item nxl-hasmenu {{ $rotaAtiva ? 'active nxl-trigger' : '' }}">
                        {{-- `#` e nao `javascript:void(0)` (a CSP bloqueia URL javascript:); o mn-admin.js
                             cancela o clique, e o tema abre o submenu. --}}
                        <a href="#" class="nxl-link" role="button">
                            <span class="nxl-micon"><i class="feather-shield"></i></span>
                            <span class="nxl-mtext">Segurança</span>
                            <span class="nxl-arrow"><i class="feather-chevron-right"></i></span>
                        </a>
                        <ul class="nxl-submenu" @if($rotaAtiva) style="display:block;" @endif>
                            @if($podeConfigurarSeguranca)
                            <li class="nxl-item {{ request()->routeIs('seguranca.configuracoes') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('seguranca.configuracoes') }}">Configurações</a>
                            </li>
                            @endif
                            @if($podeVerComputadores)
                            @php $pedidosDeComputador = app(\App\Modules\Seguranca\Services\ComputadorAutorizado::class)->contadorDoMenu(auth()->user(), request()); @endphp
                            <li class="nxl-item {{ request()->routeIs('seguranca.computadores') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('seguranca.computadores') }}">Computadores
                                    @if($pedidosDeComputador > 0)<span class="badge bg-danger rounded-pill ms-1" data-contador-computadores>{{ $pedidosDeComputador }}</span>@endif
                                </a>
                            </li>
                            @endif
                            @if($podeAuditoria)
                            <li class="nxl-item {{ request()->routeIs('auditoria.*') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('auditoria.index') }}">Auditoria</a>
                            </li>
                            @endif
                            @if($podePerfis)
                            <li class="nxl-item {{ request()->routeIs('perfis-acesso.*') ? 'active' : '' }}">
                                <a class="nxl-link" href="{{ route('perfis-acesso.index') }}">Perfis de Acesso</a>
                            </li>
                            @endif
                        </ul>
                    </li>
                    @endif
                    {{-- Usuarios --}}
                    @can('usuario.ver')
                    <li class="nxl-item">
                        <a href="{{ route('usuarios.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-user"></i></span>
                            <span class="nxl-mtext">Usuários</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Minhas Empresas --}}
                    @can('empresa.ver')
                    <li class="nxl-item">
                        <a href="{{ route('empresas.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-briefcase"></i></span>
                            <span class="nxl-mtext">Minhas Empresas</span>
                        </a>
                    </li>
                    @endcan
                    {{-- Minha Assinatura (so o Admin: preco e fatura sao assunto do dono) --}}
                    @can('viewAny', \App\Modules\Tenant\Models\Fatura::class)
                    <li class="nxl-item">
                        <a href="{{ route('assinatura.index') }}" class="nxl-link">
                            <span class="nxl-micon"><i class="feather-credit-card"></i></span>
                            <span class="nxl-mtext">Minha Assinatura</span>
                        </a>
                    </li>
                    @endcan
                </ul>
            </div>
        </div>
    </nav>

    {{-- Header --}}
    <header class="nxl-header">
        <div class="header-wrapper">
            <div class="header-left d-flex align-items-center gap-4">
                <a href="javascript:void(0);" class="nxl-head-mobile-toggler" id="mobile-collapse">
                    <div class="hamburger hamburger--arrowturn">
                        <div class="hamburger-box">
                            <div class="hamburger-inner"></div>
                        </div>
                    </div>
                </a>
                <div class="nxl-navigation-toggle">
                    <a href="javascript:void(0);" id="menu-mini-button">
                        <i class="feather-align-left"></i>
                    </a>
                    <a href="javascript:void(0);" id="menu-expander-button" style="display: none;">
                        <i class="feather-arrow-right"></i>
                    </a>
                </div>
                <div class="nxl-lavel-mega-menu-toggle d-flex d-lg-none">
                    <a href="javascript:void(0);" id="nxl-lavel-mega-menu-open">
                        <i class="feather-align-left"></i>
                    </a>
                </div>
            </div>
            <div class="header-right ms-auto">
                <div class="d-flex align-items-center">
                    {{-- Tema escuro temporariamente DESATIVADO — botao oculto ate ajustar:
                    <div class="nxl-h-item">
                        <a href="javascript:void(0);" class="nxl-head-link theme-toggle" id="themeToggle" title="Alternar tema claro/escuro" aria-label="Alternar tema claro/escuro">
                            <i class="feather-moon"></i>
                        </a>
                    </div>
                    --}}
                    @include('partials.sino-computadores')
                    @php $fotoTopo = auth()->user()->imagem_thumb_url; @endphp
                    {{-- Sem a classe `dropdown`: o common-init.min.js do Duralux varre
                         `.nxl-header .header-wrapper .dropdown` no DOMContentLoaded (so acima de
                         992px) e liga mouseover/mouseleave que abrem o menu no hover e o fecham ao
                         sair — e, como mexem na classe `show` por fora da API, dessincronizam o
                         Bootstrap e fazem o CLIQUE fechar o menu. Sem casar com o seletor, os
                         listeners nunca sao registrados e sobra o dropdown padrao do Bootstrap,
                         igual ao que ja acontece no mobile. Nao devolva a classe `dropdown` aqui. --}}
                    <div class="nxl-h-item nxl-user-menu">
                        <a href="javascript:void(0);" data-bs-toggle="dropdown" role="button" data-bs-auto-close="outside">
                            @if($fotoTopo)
                                <img src="{{ $fotoTopo }}" alt="{{ auth()->user()->nome }}" class="avatar-md rounded-circle" style="object-fit:cover;">
                            @else
                                <div class="avatar-text avatar-md bg-primary text-white">
                                    {{ mb_substr(auth()->user()->nome, 0, 1) }}
                                </div>
                            @endif
                        </a>
                        <div class="dropdown-menu dropdown-menu-end nxl-h-dropdown nxl-user-dropdown">
                            <div class="dropdown-header">
                                <div class="d-flex align-items-center">
                                    @if($fotoTopo)
                                        <img src="{{ $fotoTopo }}" alt="{{ auth()->user()->nome }}" class="avatar-md rounded-circle me-3" style="object-fit:cover;">
                                    @else
                                        <div class="avatar-text avatar-md bg-primary text-white me-3">
                                            {{ mb_substr(auth()->user()->nome, 0, 1) }}
                                        </div>
                                    @endif
                                    <div>
                                        <h6 class="text-dark mb-0">{{ auth()->user()->nome }}</h6>
                                        <span class="fs-12 fw-medium text-muted">{{ auth()->user()->email }}</span>
                                    </div>
                                </div>
                            </div>
                            <a href="{{ route('perfil.index') }}" class="dropdown-item">
                                <i class="feather-user"></i>
                                <span>Meu Perfil</span>
                            </a>
                            <div class="dropdown-divider"></div>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="dropdown-item">
                                    <i class="feather-log-out"></i>
                                    <span>Sair</span>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>

    {{-- Main Content --}}
    <main class="nxl-container">
        <div class="nxl-content">
            <div class="page-header">
                <div class="page-header-left d-flex align-items-center">
                    <div class="page-header-title">
                        <h5 class="m-b-10">@yield('titulo-pagina', 'Início')</h5>
                    </div>
                    <ul class="breadcrumb">
                        @yield('breadcrumb')
                    </ul>
                </div>
            </div>
            <div class="main-content">
                {{-- Teste gratuito da unidade: ao vencer, a licenca cai para o Gratis.
                     So o Admin ve — assinatura e assunto do dono da conta. Dentro da propria
                     tela de assinatura o aviso e redundante: la o alerta ja traz o botao. --}}
                @can('viewAny', \App\Modules\Tenant\Models\Fatura::class)
                @unless(request()->routeIs('assinatura.index'))
                @if($empresaVigente?->emTrial())
                @php $diasDeTeste = $empresaVigente->diasRestantesTrial(); @endphp
                <div class="alert alert-info d-flex align-items-center" role="alert">
                    <i class="feather-clock me-2"></i>
                    <div class="flex-grow-1">
                        <strong>Teste grátis do plano Pro.</strong>
                        @if($diasDeTeste === 0)
                            Último dia — depois esta unidade passa para o plano Grátis.
                        @else
                            Faltam {{ $diasDeTeste }} {{ $diasDeTeste === 1 ? 'dia' : 'dias' }} —
                            depois esta unidade passa para o plano Grátis.
                        @endif
                    </div>
                    <a href="{{ route('assinatura.index') }}" class="btn btn-sm btn-primary ms-2">Ver assinatura</a>
                </div>
                @elseif($empresaVigente?->podeRenovarTrial())
                <div class="alert alert-warning d-flex align-items-center" role="alert">
                    <i class="feather-alert-circle me-2"></i>
                    <div class="flex-grow-1">
                        @if($empresaVigente->trialVencido())
                            <strong>Seu teste do plano Pro terminou.</strong>
                        @else
                            <strong>Esta unidade está no plano Grátis.</strong>
                        @endif
                        Estoque e financeiro estão fora — teste o Pro por
                        {{ \App\Modules\Tenant\Models\Empresa::DIAS_DE_TRIAL }} dias ou contrate o plano.
                    </div>
                    <a href="{{ route('assinatura.index') }}" class="btn btn-sm btn-warning ms-2">Ver opções</a>
                </div>
                @endif
                @endunless
                @endcan

                {{-- Troca de senha (spec 2026-12-21): a faixa avisa 7 dias antes de a senha vencer e quando
                     o Admin agendou a troca da equipe. So avisa — o sistema segue funcionando. --}}
                @auth
                @php $avisoDeTrocaDeSenha = app(\App\Modules\Seguranca\Services\TrocaDeSenha::class)->aviso(auth()->user()); @endphp
                @if($avisoDeTrocaDeSenha !== null)
                <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status">
                    <i class="feather-clock me-1" aria-hidden="true"></i>
                    <div class="flex-grow-1">{{ $avisoDeTrocaDeSenha }}</div>
                    <a href="{{ route('senha.trocar') }}" class="btn btn-sm btn-warning">Trocar agora</a>
                </div>
                @endif
                @endauth

                {{-- Flash messages --}}
                @if(session('sucesso'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    {{ session('sucesso') }}
                    @if(session('download_automatico'))
                    {{-- Sem JS, ou se o download nao comecar sozinho: o mesmo arquivo pelo botao. Quando o
                         mn-admin.js baixa sozinho, troca o botao pelo aviso (a passagem ja foi usada). --}}
                    <div class="mt-2" data-download-automatico-botao>
                        <a href="{{ session('download_automatico') }}" class="btn btn-primary"><i class="feather-download me-2"></i>Baixar o arquivo</a>
                    </div>
                    @endif
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
                @endif

                @if(session('erro'))
                <div class="alert alert-warning alert-dismissible fade show" role="alert">
                    {{ session('erro') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
                @endif

                @if(session('info'))
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    {{ session('info') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
                @endif

                @if($mostrarErrosDoLayout)
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <ul class="mb-0">
                        @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
                @endif

                @yield('content')
            </div>
        </div>
    </main>

    <script src="{{ asset('assets/vendors/js/vendors.min.js') }}"></script>
    <script src="{{ asset('assets/js/common-init.min.js') }}"></script>
    <script src="{{ asset('assets/vendors/js/sweetalert2.min.js') }}"></script>
    {{-- Sinais do navegador do GuardaBot (fase B): arquivo da propria origem com `defer`, sem
         nonce. Preenche os POSTs da area logada e expoe window.GuardaBot, que o mn-admin.js
         poe nas chamadas AJAX. Nao renderiza nada com os sinais desligados. --}}
    <x-guarda-bot::sinais />
    {{-- JS proprio do sistema (loading de submit, helpers das chamadas AJAX). Espelha o
         public/css/mn-admin.css: asset() + ?v=filemtime, fora do Vite. --}}
    <script src="{{ asset('js/mn-admin.js') }}?v={{ filemtime(public_path('js/mn-admin.js')) }}"></script>
    <script @nonce>
        document.addEventListener('DOMContentLoaded', function() {
            // Sidebar minimenu: empurra conteúdo ao hover
            document.addEventListener('mouseover', function(e) {
                if (!document.documentElement.classList.contains('minimenu')) return;
                var nav = e.target.closest('.nxl-navigation');
                if (nav) {
                    document.documentElement.classList.add('minimenu-hover');
                } else {
                    document.documentElement.classList.remove('minimenu-hover');
                }
            });

            // Dropdown fix: ao abrir, libera overflow do table-responsive
            document.querySelectorAll('.table-responsive').forEach(function(container) {
                container.addEventListener('show.bs.dropdown', function() {
                    container.style.overflow = 'visible';
                });
                container.addEventListener('hidden.bs.dropdown', function() {
                    container.style.overflow = 'auto';
                });
            });

            // SweetAlert2: confirmação em forms com data-confirm
            document.querySelectorAll('form[data-confirm]').forEach(function(form) {
                form.addEventListener('submit', function(e) {
                    if (form.dataset.confirmed === 'true') {
                        form.removeAttribute('data-confirmed');
                        return;
                    }
                    e.preventDefault();
                    Swal.fire({
                        title: 'Tem certeza?',
                        text: form.dataset.confirm,
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#d33',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'Sim, confirmar',
                        cancelButtonText: 'Cancelar'
                    }).then(function(result) {
                        if (result.value) {
                            form.dataset.confirmed = 'true';
                            form.requestSubmit();
                        }
                    });
                });
            });

            // SweetAlert2: alertas nos forms de venda (substituir alert())
            window.swalAlerta = function(msg) {
                Swal.fire({ icon: 'warning', title: 'Atenção', text: msg, confirmButtonColor: '#3085d6' });
            };

            // Renegociacao de parcela — delegacao de evento + diagnostico no console.
            console.info('[renegociar] handler v3 ativo (delegacao no body)');
            document.body.addEventListener('click', function (e) {
                var link = e.target.closest('.js-renegociar-parcela');
                if (! link) return;
                e.preventDefault();
                e.stopPropagation();

                console.info('[renegociar] click capturado', link);

                var action = link.dataset.action;
                var valor = link.dataset.valor;
                var vencimento = link.dataset.vencimento;
                var csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

                if (! action) {
                    console.error('[renegociar] data-action ausente', link);
                    return;
                }
                if (! csrf) {
                    console.error('[renegociar] CSRF token nao encontrado no meta');
                    Swal.fire({ icon: 'error', title: 'Erro', text: 'Token CSRF ausente. Recarregue a pagina.' });
                    return;
                }
                if (typeof Swal === 'undefined') {
                    console.error('[renegociar] SweetAlert2 (Swal) nao carregado');
                    return;
                }

                Swal.fire({
                    title: 'Renegociar parcela',
                    html:
                        '<div class="text-start">' +
                        '<label class="form-label mb-1">Novo vencimento</label>' +
                        '<input id="swalVenc" type="date" class="form-control mb-3" value="' + vencimento + '" style="width:100%;max-width:100%;box-sizing:border-box;">' +
                        '<label class="form-label mb-1">Novo valor (R$)</label>' +
                        '<input id="swalValor" type="number" step="0.01" min="0.01" class="form-control mb-3" value="' + parseFloat(valor).toFixed(2) + '" style="width:100%;max-width:100%;box-sizing:border-box;">' +
                        '<label class="form-label mb-1">Motivo / observação</label>' +
                        '<textarea id="swalObs" rows="3" class="form-control" style="width:100%;max-width:100%;box-sizing:border-box;"></textarea>' +
                        '</div>',
                    showCancelButton: true,
                    confirmButtonText: 'Salvar renegociação',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#3454d1',
                    focusConfirm: false,
                    preConfirm: function () {
                        var v = document.getElementById('swalVenc').value;
                        var vl = document.getElementById('swalValor').value;
                        if (!v || !vl) {
                            Swal.showValidationMessage('Preencha vencimento e valor.');
                            return false;
                        }
                        return { vencimento: v, valor: vl, obs: document.getElementById('swalObs').value };
                    }
                }).then(function (res) {
                    console.info('[renegociar] swal resultado', res);
                    // Compatibilidade com SweetAlert2 antigo (sem `isConfirmed`):
                    // o que importa e ter `value` (preenchido pelo preConfirm).
                    if (! res || ! res.value) return;

                    var form = document.createElement('form');
                    form.method = 'POST';
                    form.action = action;
                    form.style.display = 'none';
                    form.acceptCharset = 'UTF-8';

                    function input(name, value) {
                        var i = document.createElement('input');
                        i.type = 'hidden';
                        i.name = name;
                        i.value = value;
                        return i;
                    }
                    form.appendChild(input('_token', csrf));
                    form.appendChild(input('_method', 'PATCH'));
                    form.appendChild(input('data_vencimento', res.value.vencimento));
                    form.appendChild(input('valor', res.value.valor));
                    form.appendChild(input('observacao', res.value.obs || ''));

                    document.body.appendChild(form);
                    console.info('[renegociar] submetendo form', { action: action });
                    form.submit();
                }).catch(function (err) {
                    console.error('[renegociar] erro no Swal.fire().then()', err);
                });
            });
        });
    </script>

    {{-- SweetAlert2: flash messages.
         `@json` e nao `'{{ }}'`: interpolar dentro de aspas simples exibia `&quot;` no lugar
         das aspas da mensagem e quebrava o script inteiro se o texto tivesse apostrofo. --}}
    @if(session('sucesso'))
    <script @nonce>
        Swal.fire({ icon: 'success', title: 'Sucesso!', text: @json(session('sucesso')), timer: 3000, showConfirmButton: false });
    </script>
    @endif
    @if(session('erro'))
    <script @nonce>
        Swal.fire({ icon: 'error', title: 'Erro', text: @json(session('erro')) });
    </script>
    @endif
    @if($mostrarErrosDoLayout)
    <script @nonce>
        (function () {
            var msgs = @json($errors->all());
            Swal.fire({
                icon: 'warning',
                title: 'Revise os campos destacados',
                html: '<ul style="text-align:left;margin:0;padding-left:1.2rem;line-height:1.7;">' + msgs.map(function (m) {
                    var d = document.createElement('div'); d.textContent = m; return '<li>' + d.innerHTML + '</li>';
                }).join('') + '</ul>',
                confirmButtonColor: '#3454d1',
            });
        })();
    </script>
    @endif
    {{-- Máscaras e CEP auto-fill --}}
    <script @nonce>
    document.addEventListener('DOMContentLoaded', function() {
        function aplicarMascara(input, mascara) {
            input.addEventListener('input', function() {
                var v = this.value.replace(/\D/g, '');
                var r = '';
                var i = 0;
                for (var m = 0; m < mascara.length && i < v.length; m++) {
                    if (mascara[m] === '0') {
                        r += v[i]; i++;
                    } else {
                        r += mascara[m];
                    }
                }
                this.value = r;
            });
        }

        document.querySelectorAll('.mask-telefone').forEach(function(el) { aplicarMascara(el, '(00) 00000-0000'); });
        document.querySelectorAll('.mask-cpf').forEach(function(el) { aplicarMascara(el, '000.000.000-00'); });
        document.querySelectorAll('.mask-cep').forEach(function(el) { aplicarMascara(el, '00000-000'); });
        document.querySelectorAll('.mask-data').forEach(function(el) { aplicarMascara(el, '00/00/0000'); });

        // CEP auto-fill via ViaCEP
        document.querySelectorAll('.mask-cep').forEach(function(el) {
            el.addEventListener('blur', function() {
                var cep = this.value.replace(/\D/g, '');
                if (cep.length !== 8) return;
                fetch('https://viacep.com.br/ws/' + cep + '/json/')
                    .then(function(r) { return r.json(); })
                    .then(function(d) {
                        if (d.erro) return;
                        var f = function(id, val) { var el = document.getElementById(id); if (el && val) el.value = val; };
                        f('logradouro', d.logradouro);
                        f('bairro', d.bairro);
                        f('cidade', d.localidade);
                        var estado = document.getElementById('estado');
                        if (estado && d.uf) { estado.value = d.uf; }
                    })
                    .catch(function() {});
            });
        });
    });
    </script>
    <script @nonce>
    function initAjaxSearch(config) {
        var input = document.getElementById(config.inputId);
        var hidden = document.getElementById(config.hiddenId);
        if (!input) return;

        var dropdown = document.createElement('div');
        dropdown.className = 'ajax-search-dropdown';
        dropdown.style.cssText = 'display:none;position:absolute;z-index:1050;background:#fff;border:1px solid #dee2e6;border-top:0;border-radius:0 0 6px 6px;max-height:250px;overflow-y:auto;width:100%;box-shadow:0 4px 12px rgba(0,0,0,.15);';
        input.parentElement.style.position = 'relative';
        input.parentElement.appendChild(dropdown);

        var timer = null;

        input.addEventListener('input', function() {
            var q = this.value.trim();
            if (hidden) hidden.value = '';
            if (config.onClear) config.onClear();
            clearTimeout(timer);
            if (q.length < 2) { dropdown.style.display = 'none'; return; }
            timer = setTimeout(function() {
                // Cabecalho dos sinais do GuardaBot, 423 ("confirme que e voce") e 401 (sessao
                // encerrada): mn-admin.js. Sem ele, a busca segue como antes.
                var cabecalhos = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
                fetch(config.url + '?q=' + encodeURIComponent(q), {
                    headers: window.MN ? MN.cabecalhosAjax(cabecalhos) : cabecalhos
                })
                .then(function(r) { return window.MN && MN.pedirConfirmacaoSeNecessario(r) ? null : r.json(); })
                .then(function(items) {
                    if (items === null) return;
                    if (!items.length) {
                        dropdown.innerHTML = '<div style="padding:10px 14px;color:#6c757d;">Nenhum resultado</div>';
                        dropdown.style.display = 'block';
                        return;
                    }
                    dropdown.innerHTML = '';
                    items.forEach(function(item) {
                        var div = document.createElement('div');
                        div.style.cssText = 'padding:10px 14px;cursor:pointer;border-bottom:1px solid #f0f0f0;';
                        div.innerHTML = config.renderItem(item);
                        div.addEventListener('mouseenter', function() { this.style.background = '#f8f9fa'; });
                        div.addEventListener('mouseleave', function() { this.style.background = '#fff'; });
                        div.addEventListener('click', function() {
                            input.value = config.displayText(item);
                            if (hidden) hidden.value = item.id;
                            dropdown.style.display = 'none';
                            if (config.onSelect) config.onSelect(item);
                        });
                        dropdown.appendChild(div);
                    });
                    dropdown.style.display = 'block';
                });
            }, 300);
        });

        input.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') dropdown.style.display = 'none';
        });

        document.addEventListener('click', function(e) {
            if (!input.parentElement.contains(e.target)) dropdown.style.display = 'none';
        });
    }
    </script>

    <script @nonce>
    // Atalho que expande accordion + seleciona aba especifica em cards (venda/pagamento/despesa)
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('[data-open-payments]');
        if (!trigger) return;
        e.preventDefault();

        const collapseEl = document.querySelector(trigger.dataset.openPayments);
        const tabEl = document.querySelector(`[data-bs-target="${trigger.dataset.targetTab}"]`);
        if (!collapseEl || !tabEl) return;

        bootstrap.Collapse.getOrCreateInstance(collapseEl).show();
        bootstrap.Tab.getOrCreateInstance(tabEl).show();

        collapseEl.addEventListener('shown.bs.collapse', function handler() {
            collapseEl.removeEventListener('shown.bs.collapse', handler);
            collapseEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });
    </script>

    {{-- Tema escuro temporariamente DESATIVADO — JS do toggle (reativar com o botao e o guard no head):
    <script @nonce>
    (function () {
        var KEY = 'app-skin-dark';
        var btn = document.getElementById('themeToggle');
        if (!btn) return;
        var icon = btn.querySelector('i');
        function isDark() { return document.documentElement.classList.contains('app-skin-dark'); }
        function syncIcon() { if (icon) { icon.className = isDark() ? 'feather-sun' : 'feather-moon'; } }
        syncIcon();
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var dark = document.documentElement.classList.toggle('app-skin-dark');
            try { localStorage.setItem(KEY, dark ? 'app-skin-dark' : 'app-skin-light'); } catch (_) {}
            syncIcon();
        });
    })();
    </script>
    --}}

    @include('partials.modal-recibo')

    @stack('js')
</body>

</html>
