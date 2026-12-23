<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="utf-8">
    <meta http-equiv="x-ua-compatible" content="IE=edge">
    {{-- viewport-fit=cover libera env(safe-area-inset-*), usado pela barra de acoes fixa no mobile --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- "Confirme que e voce" numa janela sobre o formulario (ADR-0038, confirmar-identidade.js). --}}
    <meta name="mn-identidade-situacao" content="{{ route('identidade.situacao') }}">
    <meta name="mn-identidade-confirmar" content="{{ route('identidade.confirmar.enviar') }}">
    <meta name="mn-login" content="{{ route('login') }}">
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
    {{-- Escala de texto legivel (a mesma das telas de entrada). --}}
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tipografia.css') }}?v={{ filemtime(public_path('css/mn-tipografia.css')) }}">
    {{-- Visual novo (etapa 2): as fontes e os tokens das telas de entrada, e a camada da moldura.
         Cores, fontes e medidas moram SO em mn-tokens.css; a camada so usa var(--mn-*). --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500..800&family=Hanken+Grotesk:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-tokens.css') }}?v={{ filemtime(public_path('css/mn-tokens.css')) }}">
    <link rel="stylesheet" type="text/css" href="{{ asset('css/mn-painel.css') }}?v={{ filemtime(public_path('css/mn-painel.css')) }}">
</head>

<body class="mn-painel">
@php
    // A licenca e da empresa em contexto, nao da rede: duas unidades da mesma rede
    // podem estar em planos diferentes, e a sidebar acompanha a troca de contexto. Com
    // "Todas as empresas", vale o plano mais completo da selecao — a mesma regra das rotas
    // (`PlanoVigente::resolver`). O aviso do teste gratis segue a unidade padrao.
    $empresaVigente = \App\Support\PlanoVigente::empresa();
    $planoVigente = \App\Support\PlanoVigente::resolver();

    // Erros de validacao: a lista no topo do conteudo e o SweetAlert "Revise os campos
    // destacados". Uma tela com lugar proprio para eles (ex.: a auditoria, na barra) define a
    // secao `erros-na-propria-tela` e fica sem os dois — senao a mesma mensagem apareceria tres
    // vezes.
    $mostrarErrosDoLayout = $errors->any() && ! \Illuminate\Support\Facades\View::hasSection('erros-na-propria-tela');
@endphp

    {{-- Sidebar Navigation --}}
    {{-- Menu azul da marca (visual novo, etapa 2): solto das bordas no computador; no celular vira
         gaveta. O dado vem de App\Support\Menu\MenuLateral (permissao + licenca). --}}
    @php $secoesDoMenu = \App\Support\Menu\MenuLateral::para(auth()->user(), $planoVigente); @endphp
    <nav class="mn-menu" id="menu-principal" data-menu aria-label="Menu principal">
        <div class="mn-menu-marca">
            <a href="{{ route('dashboard') }}" class="mn-menu-logo">
                @include('partials.logo-mark', ['size' => 36])
                <span>Meu Negócio</span>
            </a>
        </div>
        @include('partials.menu-lateral', ['secoes' => $secoesDoMenu])
    </nav>

    {{-- Header --}}
    <header class="nxl-header">
        <div class="header-wrapper">
            <div class="header-left d-flex align-items-center gap-4">
                <a href="#" role="button" class="nxl-head-mobile-toggler" id="mobile-collapse" aria-label="Abrir o menu">
                    <div class="hamburger hamburger--arrowturn">
                        <div class="hamburger-box">
                            <div class="hamburger-inner"></div>
                        </div>
                    </div>
                </a>
                <div class="nxl-navigation-toggle">
                    <a href="#" role="button" id="menu-mini-button" aria-label="Recolher o menu" title="Recolher o menu">
                        <i class="feather-align-left"></i>
                    </a>
                    <a href="#" role="button" id="menu-expend-button" style="display: none;" aria-label="Expandir o menu" title="Expandir o menu">
                        <i class="feather-arrow-right"></i>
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
                    @include('partials.sino')
                    @php $fotoTopo = auth()->user()->imagem_thumb_url; @endphp
                    {{-- Sem a classe `dropdown`: o common-init.min.js do Duralux varre
                         `.nxl-header .header-wrapper .dropdown` no DOMContentLoaded (so acima de
                         992px) e liga mouseover/mouseleave que abrem o menu no hover e o fecham ao
                         sair — e, como mexem na classe `show` por fora da API, dessincronizam o
                         Bootstrap e fazem o CLIQUE fechar o menu. Sem casar com o seletor, os
                         listeners nunca sao registrados e sobra o dropdown padrao do Bootstrap,
                         igual ao que ja acontece no mobile. Nao devolva a classe `dropdown` aqui. --}}
                    <div class="nxl-h-item nxl-user-menu">
                        <a href="#" data-bs-toggle="dropdown" role="button" data-bs-auto-close="outside" aria-label="Menu da conta">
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
                @php
                    // Breadcrumb de um item so e sem link e so a pagina atual: repetia o titulo
                    // ("Caixa | Caixa"). Nesse caso some, e o titulo fica sem a barra divisoria.
                    $trilha = trim(\Illuminate\Support\Facades\View::yieldContent('breadcrumb'));
                    $temTrilha = $trilha !== '' && (substr_count($trilha, '<li') > 1 || str_contains($trilha, '<a '));
                @endphp
                <div class="page-header-left d-flex align-items-center">
                    <div class="page-header-title">
                        <h5 class="m-b-10 {{ $temTrilha ? '' : 'mn-titulo-sem-trilha' }}">@yield('titulo-pagina', 'Início')</h5>
                    </div>
                    @if($temTrilha)
                    <ul class="breadcrumb">
                        {!! $trilha !!}
                    </ul>
                    @endif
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
    {{-- Moldura do painel: o "Ajustes" do menu, a gaveta e a barra do celular. Sem JS tudo funciona. --}}
    <script src="{{ asset('js/mn-painel.js') }}?v={{ filemtime(public_path('js/mn-painel.js')) }}"></script>
    {{-- Pergunta antes de enviar `form[data-confirmar-identidade]` e confirma por cima da pagina (ADR-0038).
         Unica entry do Vite no layout (regra ui-duralux): toda pagina admin depende dela no vite.config.js. --}}
    @vite('resources/js/confirmar-identidade.js')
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
