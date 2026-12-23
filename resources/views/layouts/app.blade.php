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
            {{-- So no celular (gaveta). Sem JS, `#` tira o :target e a gaveta fecha. --}}
            <a href="#" class="mn-botao mn-botao-secundario mn-menu-fechar" data-menu-fechar>Fechar</a>
        </div>
        @include('partials.menu-lateral', ['secoes' => $secoesDoMenu])
    </nav>
    {{-- Fundo escurecido atras da gaveta: tocar nele fecha (sem JS, pelo mesmo `#`). --}}
    <a href="#" class="mn-escurecer" data-menu-escurecer tabindex="-1" aria-hidden="true"></a>
    @include('partials.moldura.barra-celular', ['itens' => \App\Support\Menu\BarraDoCelular::para($secoesDoMenu)])

    {{-- Conteudo: a faixa de cima (titulo, trilha, unidade, sino e pessoa), sem fundo proprio e
         rolando com a pagina, e o miolo da tela. `.nxl-container`/`.nxl-content`/`.main-content`
         continuam: o miolo das telas usa os espacamentos do tema. --}}
    <div class="nxl-container">
        @php
            // Trilha de um item so e sem link e so a pagina atual: repetia o titulo ("Caixa > Caixa").
            $trilha = trim(\Illuminate\Support\Facades\View::yieldContent('breadcrumb'));
            $temTrilha = $trilha !== '' && (substr_count($trilha, '<li') > 1 || str_contains($trilha, '<a '));
            $pessoa = auth()->user();
            $fotoTopo = $pessoa->imagem_thumb_url;
            $perfilDaPessoa = $pessoa->getRoleNames()->first();
        @endphp
        <header class="mn-topo">
            <a href="{{ route('dashboard') }}" class="mn-topo-marca">
                @include('partials.logo-mark', ['size' => 36])
                <span class="visually-hidden">Meu Negócio — Início</span>
            </a>
            <div class="mn-topo-texto">
                <h1 class="mn-topo-titulo">@yield('titulo-pagina', 'Início')</h1>
                @if(\Illuminate\Support\Facades\View::hasSection('subtitulo-pagina'))
                <p class="mn-topo-subtitulo">@yield('subtitulo-pagina')</p>
                @endif
                @if($temTrilha)
                <ol class="mn-trilha" aria-label="Você está em">
                    {!! $trilha !!}
                </ol>
                @endif
            </div>
            {{-- So nas telas que mostram dados por unidade e ja tinham o filtro (spec secao 6): a tela
                 pede com @section('unidade-no-topo', '1'). O partial nao desenha nada com uma unidade so. --}}
            @if(\Illuminate\Support\Facades\View::hasSection('unidade-no-topo'))
            <div class="mn-topo-unidade">
                @include('partials.filtro-empresa-listagem', ['modo' => 'topo'])
            </div>
            @endif
            <div class="mn-topo-acoes">
                @include('partials.sino')
                {{-- Sem a classe `dropdown` no wrapper: o common-init.min.js do Duralux liga hover nos
                     `.dropdown` do cabecalho e dessincroniza o Bootstrap (o clique fechava o menu). --}}
                <div class="mn-pessoa">
                    <button type="button" class="mn-pessoa-botao" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                        @if($fotoTopo)
                            <img src="{{ $fotoTopo }}" alt="" class="mn-pessoa-foto">
                        @else
                            <span class="mn-pessoa-foto" aria-hidden="true">{{ mb_substr($pessoa->nome, 0, 1) }}</span>
                        @endif
                        <span class="mn-pessoa-texto">
                            <span class="mn-pessoa-nome">{{ $pessoa->nome }}</span>
                            @if($perfilDaPessoa)<span class="mn-pessoa-perfil">{{ $perfilDaPessoa }}</span>@endif
                        </span>
                        <i class="feather-chevron-down mn-pessoa-seta" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end mn-pessoa-menu">
                        <div class="mn-pessoa-menu-cabeca">
                            <strong>{{ $pessoa->nome }}</strong>
                            <span>{{ $pessoa->email }}</span>
                        </div>
                        <a href="{{ route('perfil.index') }}" class="dropdown-item">
                            <i class="feather-user" aria-hidden="true"></i>
                            <span>Meu perfil</span>
                        </a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="dropdown-item">
                                <i class="feather-log-out" aria-hidden="true"></i>
                                <span>Sair</span>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <main class="nxl-content">
            <div class="main-content">
                {{-- Teste gratuito da unidade: ao vencer, a licenca cai para o Gratis.
                     So o Admin ve — assinatura e assunto do dono da conta. Dentro da propria
                     tela de assinatura o aviso e redundante: la o alerta ja traz o botao. --}}
                @can('viewAny', \App\Modules\Tenant\Models\Fatura::class)
                @unless(request()->routeIs('assinatura.index'))
                @if($empresaVigente?->emTrial())
                @php $diasDeTeste = $empresaVigente->diasRestantesTrial(); @endphp
                <div class="mn-aviso mn-aviso-azul" role="alert">
                    <i class="feather-clock" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">
                        <strong>Teste grátis do plano Pro.</strong>
                        @if($diasDeTeste === 0)
                            Último dia — depois esta unidade passa para o plano Grátis.
                        @else
                            Faltam {{ $diasDeTeste }} {{ $diasDeTeste === 1 ? 'dia' : 'dias' }} —
                            depois esta unidade passa para o plano Grátis.
                        @endif
                    </div>
                    <a href="{{ route('assinatura.index') }}" class="mn-botao mn-botao-secundario">Ver assinatura</a>
                </div>
                @elseif($empresaVigente?->podeRenovarTrial())
                <div class="mn-aviso mn-aviso-amarelo" role="alert">
                    <i class="feather-alert-circle" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">
                        @if($empresaVigente->trialVencido())
                            <strong>Seu teste do plano Pro terminou.</strong>
                        @else
                            <strong>Esta unidade está no plano Grátis.</strong>
                        @endif
                        Estoque e financeiro estão fora — teste o Pro por
                        {{ \App\Modules\Tenant\Models\Empresa::DIAS_DE_TRIAL }} dias ou contrate o plano.
                    </div>
                    <a href="{{ route('assinatura.index') }}" class="mn-botao mn-botao-secundario">Ver opções</a>
                </div>
                @endif
                @endunless
                @endcan

                {{-- Troca de senha (spec 2026-12-21): a faixa avisa 7 dias antes de a senha vencer e quando
                     o Admin agendou a troca da equipe. So avisa — o sistema segue funcionando. --}}
                @auth
                @php $avisoDeTrocaDeSenha = app(\App\Modules\Seguranca\Services\TrocaDeSenha::class)->aviso(auth()->user()); @endphp
                @if($avisoDeTrocaDeSenha !== null)
                <div class="mn-aviso mn-aviso-amarelo" role="status">
                    <i class="feather-clock" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">{{ $avisoDeTrocaDeSenha }}</div>
                    <a href="{{ route('senha.trocar') }}" class="mn-botao mn-botao-secundario">Trocar agora</a>
                </div>
                @endif
                @endauth

                {{-- Flash messages --}}
                @if(session('sucesso'))
                <div class="alert mn-aviso mn-aviso-verde fade show" role="alert">
                    <i class="feather-check-circle" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">{{ session('sucesso') }}</div>
                    @if(session('download_automatico'))
                    {{-- Sem JS, ou se o download nao comecar sozinho: o mesmo arquivo pelo botao. Quando o
                         mn-admin.js baixa sozinho, troca o botao pelo aviso (a passagem ja foi usada). --}}
                    <div data-download-automatico-botao>
                        <a href="{{ session('download_automatico') }}" class="mn-botao mn-botao-primario"><i class="feather-download" aria-hidden="true"></i>Baixar o arquivo</a>
                    </div>
                    @endif
                    <button type="button" class="mn-botao mn-botao-secundario mn-aviso-fechar" data-bs-dismiss="alert">Fechar</button>
                </div>
                @endif

                @if(session('erro'))
                <div class="alert mn-aviso mn-aviso-vermelho fade show" role="alert">
                    <i class="feather-alert-triangle" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">{{ session('erro') }}</div>
                    <button type="button" class="mn-botao mn-botao-secundario mn-aviso-fechar" data-bs-dismiss="alert">Fechar</button>
                </div>
                @endif

                @if(session('info'))
                <div class="alert mn-aviso mn-aviso-azul fade show" role="alert">
                    <i class="feather-info" aria-hidden="true"></i>
                    <div class="mn-aviso-texto">{{ session('info') }}</div>
                    <button type="button" class="mn-botao mn-botao-secundario mn-aviso-fechar" data-bs-dismiss="alert">Fechar</button>
                </div>
                @endif

                @if($mostrarErrosDoLayout)
                <div class="alert mn-aviso mn-aviso-vermelho fade show" role="alert">
                    <i class="feather-alert-triangle" aria-hidden="true"></i>
                    <ul class="mn-aviso-texto mb-0">
                        @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                    <button type="button" class="mn-botao mn-botao-secundario mn-aviso-fechar" data-bs-dismiss="alert">Fechar</button>
                </div>
                @endif

                @yield('content')
            </div>
        </main>
    </div>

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


    @include('partials.modal-recibo')

    @stack('js')
</body>

</html>
