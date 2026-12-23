@extends('layouts.app')

@section('titulo', 'Auditoria - Meu Negócio')
@section('titulo-pagina', 'Auditoria')
@section('breadcrumb')
    <li class="breadcrumb-item">Administração</li>
    <li class="breadcrumb-item active">Auditoria</li>
@endsection
{{-- Os erros do recorte aparecem so no alerta da barra: o layout nao repete a lista nem o SweetAlert. --}}
@section('erros-na-propria-tela', '1')

{{--
    Auditoria (so o Admin) de um periodo de 1 a 31 dias. Uma barra (periodo, setas, filtros,
    exportar) e uma grade: coluna Resumo (pontos de atencao e pessoas, no ESCOPO — periodo +
    unidade), linha do tempo (com todos os filtros) e o painel de detalhe.

    Funciona sem o JS da tela: periodo, atalhos, pontos, pessoas e "Carregar mais" sao links GET,
    o detalhe abre inline com <details> e as gavetas (Resumo < 992px) sao offcanvas do Bootstrap.
    `resources/js/auditoria.js` (raiz `[data-auditoria]`, que ganha a classe `aud-js`) liga o
    carregamento por JSON (botao e rolagem infinita, com "Tentar de novo" na falha), o painel de
    detalhe (clique ou Enter numa acao), a busca de pessoas e a limpeza das gavetas quando a
    janela alarga (o Bootstrap JS do Duralux e o 5.0.2). CSP com nonce (ADR-0023): nenhum script
    inline aqui.

    Grade: >=1400 tres colunas; 992-1399 resumo | lista e o detalhe vira offcanvas (`offcanvas-xxl`);
    <992 uma coluna e o resumo vira offcanvas (`offcanvas-lg`), aberto pelo botao "Resumo" da barra.
--}}
@php
    // Links da tela: o periodo e os filtros vao sempre juntos, nesta ordem. `$troca` muda um
    // parametro (null tira o filtro; `$outro->parametros()` troca o periodo). O cursor nunca
    // entra: mudar o recorte volta ao topo.
    $parametrosDaTela = fn (array $troca = []): array => array_filter(
        array_merge(
            ['de' => $periodo->de, 'ate' => $periodo->ate, 'pessoa' => null, 'unidade' => null, 'categoria' => null, 'modulo' => null, 'ponto' => null, 'atencao' => null],
            $filtros->parametros(),
            $troca,
        ),
        fn ($valor) => $valor !== null && $valor !== '',
    );
    $urlTela = fn (array $troca = []): string => route('auditoria.index', $parametrosDaTela($troca));
    $noPeriodo = $periodo->umDia() ? 'neste dia' : 'neste período';
@endphp

@push('css')
<style>
    /* ── Cores e medidas da tela ──
       So o azul (--cor-destaque) e os neutros (--cor-fundo/-borda/-texto...) tem variavel no tema
       (public/css/mn-admin.css): as tintas do azul saem dele por color-mix. Vermelho e ambar sao
       os do Duralux (.text-danger/.text-warning — o --bs-danger do Bootstrap e outro tom) e nao
       tem variavel. Dois pares separados de proposito:
       - "-texto": texto vermelho/ambar sobre o fundo da tela ou as tintas claras (selos,
         contagens, "N de atencao", icones, a falha do "Carregar mais"). Escuro no tema claro,
         CLARO no escuro (html.app-skin-dark, logo abaixo) — >= 4.5:1 nos dois.
       - "-forte": fundo cheio (item ativo, selo vermelho) com texto branco por cima; escuro o
         bastante para o branco passar no AA, e igual nos dois temas. */
    .aud-tela {
        --aud-destaque-suave: color-mix(in srgb, var(--cor-destaque) 8%, transparent);
        --aud-destaque-anel: color-mix(in srgb, var(--cor-destaque) 12%, transparent);
        --aud-destaque-medio: color-mix(in srgb, var(--cor-destaque) 14%, transparent);
        --aud-destaque-borda: color-mix(in srgb, var(--cor-destaque) 30%, transparent);
        --aud-perigo: #ea4d4d;
        --aud-perigo-forte: #b42318;
        --aud-perigo-texto: #b42318;
        --aud-aviso: #ffa21d;
        --aud-aviso-forte: #a76400;
        --aud-aviso-texto: #8a5200;
        --aud-sobre-cor: #fff;
        /* Topo das colunas que grudam: so o respiro. A faixa de cima do visual novo rola com a
           pagina (o cabecalho fixo de 80px do Duralux saiu). */
        --aud-topo: 16px;
    }
    /* Tema escuro (fundo #1b2333/#151c29): os tons escuros dariam ~2.4:1 — vao os claros
       (#f97066 ~5.7:1, #fdb022 ~8.6:1 sobre o --cor-fundo escuro). */
    html.app-skin-dark .aud-tela {
        --aud-perigo-texto: #f97066;
        --aud-aviso-texto: #fdb022;
    }
    .aud-tela [hidden] { display: none !important; }
    /* Texto vermelho/ambar sobre as tintas claras: os tons do Duralux nao passam no contraste AA
       em texto pequeno — na tela vao os do par "-texto". O selo vermelho cheio usa o "-forte".
       O tema escuro do Duralux tem o proprio `html.app-skin-dark .text-danger` com !important:
       o seletor do escuro aqui precisa ser mais especifico que ele. */
    .aud-tela .text-danger, html.app-skin-dark .aud-tela .text-danger { color: var(--aud-perigo-texto) !important; }
    .aud-tela .text-warning, html.app-skin-dark .aud-tela .text-warning { color: var(--aud-aviso-texto) !important; }
    .aud-tela .badge.bg-danger { background-color: var(--aud-perigo-forte) !important; }

    /* ── Barra: periodo, setas, filtros, exportar ── */
    /* A barra decide a quebra pela PROPRIA largura (container query): a coluna do menu do
       Duralux come 100-280px, e a largura da janela nao diz quanto sobra. */
    .aud-barra { container-type: inline-size; }
    .aud-barra .card-body { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; padding: .75rem 1rem; }
    .aud-periodo { display: flex; align-items: center; gap: .375rem; }
    .aud-seta { width: 40px; height: 44px; padding: 0; display: inline-flex; align-items: center; justify-content: center; }
    .aud-seta i { font-size: 16px; }
    .aud-seta:disabled { opacity: .45; }
    .aud-periodo-btn { min-width: 210px; height: 44px; display: flex; flex-direction: column; align-items: flex-start; justify-content: center; gap: 1px; padding: 0 .75rem; border: 1px solid var(--cor-borda); border-radius: 8px; background: var(--cor-fundo); color: var(--cor-texto); text-align: left; }
    .aud-periodo-btn:hover { background: var(--cor-fundo-escuro); }
    .aud-periodo-btn[aria-expanded="true"] { border-color: var(--cor-destaque); box-shadow: 0 0 0 3px var(--aud-destaque-anel); }
    .aud-periodo-rotulo { font-size: 12px; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--cor-texto-claro); line-height: 1.2; }
    .aud-periodo-datas { display: flex; align-items: center; gap: .4rem; font-size: .875rem; font-weight: 700; line-height: 1.3; }
    .aud-periodo-datas i { font-size: 13px; color: var(--cor-icone); }
    .dropdown .dropdown-menu.aud-periodo-pop { width: 380px; max-width: calc(100vw - 2rem); }
    .aud-pop-titulo { margin: 0 0 .5rem; font-size: .66rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-atalhos { display: grid; grid-template-columns: 1fr 1fr; gap: .375rem; }
    .aud-atalho { display: flex; align-items: center; justify-content: space-between; gap: .375rem; height: 36px; padding: 0 .625rem; border: 1px solid var(--cor-borda); border-radius: 8px; color: var(--cor-texto); font-size: .78rem; font-weight: 600; text-decoration: none; }
    .aud-atalho small { font-size: .68rem; font-weight: 500; color: var(--cor-texto-claro); }
    .aud-atalho:hover, .aud-atalho:focus-visible { background: var(--cor-fundo-escuro); color: var(--cor-texto); }
    .aud-atalho[aria-current="true"] { border-color: var(--cor-destaque); background: var(--aud-destaque-suave); color: var(--cor-destaque); }
    .aud-personalizado { margin-top: .75rem; padding-top: .75rem; border-top: 1px solid var(--cor-borda); }
    .aud-personalizado .form-control { height: 36px; padding: .25rem .5rem; font-size: .8125rem; }
    .aud-personalizado .btn { height: 36px; }
    .aud-pop-aviso { margin: .5rem 0 0; font-size: .72rem; line-height: 1.4; color: var(--cor-texto-claro); }
    .aud-filtros { flex: 1 1 auto; min-width: 0; display: flex; flex-wrap: wrap; gap: .5rem; margin: 0; }
    .aud-filtros .form-select { flex: 1 1 0; width: auto; min-width: 130px; max-width: 220px; height: 44px; padding-top: .375rem; padding-bottom: .375rem; padding-right: 2rem; font-size: .8125rem; }
    .aud-acoes { margin-left: auto; display: flex; align-items: center; gap: .5rem; }
    .aud-acoes > .btn, .aud-acoes .dropdown > .btn, .aud-barra .aud-limpar { height: 44px; display: inline-flex; align-items: center; }
    .aud-barra .aud-limpar { flex: 0 0 auto; }
    .dropdown .dropdown-menu.aud-exportar { width: 360px; max-width: calc(100vw - 2rem); }
    .aud-exportar .form-control { padding: .55rem .65rem; font-size: .8125rem; }
    /* Barra estreita: periodo e Exportar na 1a linha, os filtros descem juntos para a 2a. */
    @container (max-width: 1180px) { .aud-filtros { order: 5; flex-basis: 100%; } }
    @container (max-width: 540px) { .aud-periodo { flex: 1 1 100%; } .aud-periodo .dropdown { flex: 1 1 auto; } .aud-periodo-btn { min-width: 0; width: 100%; } .aud-filtros .form-select { flex: 1 1 140px; max-width: none; } }

    /* ── Grade ── */
    .aud-grade { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; align-items: start; }
    @media (min-width: 992px) {
        .aud-grade { grid-template-columns: 270px minmax(0, 1fr); }
    }
    @media (min-width: 1400px) {
        /* O menu do Duralux come ate 280px: entre 1400 e 1599 as laterais estreitam para a
           linha do tempo nao ficar espremida. */
        .aud-grade { grid-template-columns: 260px minmax(0, 1fr) 330px; }
    }
    @media (min-width: 1600px) { .aud-grade { grid-template-columns: 290px minmax(0, 1fr) 380px; } }
    /* O JS do Bootstrap embarcado no Duralux e o 5.0.2 (o CSS e o 5.3): a gaveta abre com um
       `.modal-backdrop` (z-index 1050, acima dos 1045 da gaveta) e fecha deixando
       `visibility: hidden` em linha — que esconderia a coluna se a janela alargar depois (o JS
       da tela limpa ao virar coluna; isto segura a tela sem ele). */
    @media (max-width: 991.98px) { #aud-resumo { z-index: 1055; } }
    @media (max-width: 1399.98px) { #aud-painel { z-index: 1055; } }
    @media (min-width: 992px) { #aud-resumo { visibility: visible !important; } }
    @media (min-width: 1400px) { #aud-painel { visibility: visible !important; } }

    /* ── Coluna Resumo ── */
    #aud-resumo { --bs-offcanvas-bg: var(--cor-fundo-escuro); }
    .aud-lateral .offcanvas-body { gap: 1rem; }
    .aud-cartao-cab { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .875rem 1rem .5rem; }
    .aud-cartao-cab h2 { margin: 0; font-size: .875rem; font-weight: 700; color: var(--cor-texto); white-space: nowrap; }
    .aud-chip-mini { height: 26px; display: inline-flex; align-items: center; gap: .25rem; padding: 0 .625rem; border: 1px solid var(--cor-borda); border-radius: 999px; font-size: .72rem; font-weight: 600; color: var(--cor-texto-claro); text-decoration: none; white-space: nowrap; }
    .aud-chip-mini:hover, .aud-chip-mini:focus-visible { border-color: var(--cor-destaque); color: var(--cor-destaque); }
    .aud-chip-mini[aria-current="true"] { border-color: var(--cor-destaque); background: var(--aud-destaque-suave); color: var(--cor-destaque); }
    .aud-tiles { display: flex; flex-direction: column; gap: .25rem; padding: 0 .75rem .75rem; }
    .aud-grupo-lat { padding: .375rem .125rem .125rem; font-size: .66rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-tile { display: flex; align-items: center; gap: .625rem; min-height: 38px; padding: .3rem .625rem .3rem .375rem; border: 1px solid transparent; border-radius: 9px; color: var(--cor-texto); font-size: .8125rem; text-decoration: none; }
    .aud-tile-danger { background: color-mix(in srgb, var(--aud-perigo) 5%, transparent); border-color: color-mix(in srgb, var(--aud-perigo) 16%, transparent); }
    .aud-tile-warning { background: color-mix(in srgb, var(--aud-aviso) 7%, transparent); border-color: color-mix(in srgb, var(--aud-aviso) 24%, transparent); }
    .aud-tile:hover, .aud-tile:focus-visible { color: var(--cor-texto); filter: brightness(.98); }
    .aud-tile-ic { width: 26px; height: 26px; border-radius: 7px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .aud-tile-ic i { font-size: 13px; }
    .aud-tile-r { flex: 1 1 auto; min-width: 0; line-height: 1.25; }
    .aud-tile-n { min-width: 24px; text-align: right; font-size: .875rem; font-weight: 700; font-variant-numeric: tabular-nums; }
    .aud-tile-danger[aria-current="true"] { background: var(--aud-perigo-forte); border-color: var(--aud-perigo-forte); color: var(--aud-sobre-cor); }
    .aud-tile-warning[aria-current="true"] { background: var(--aud-aviso-forte); border-color: var(--aud-aviso-forte); color: var(--aud-sobre-cor); }
    .aud-tile[aria-current="true"] .aud-tile-ic { background: color-mix(in srgb, var(--aud-sobre-cor) 20%, transparent) !important; color: var(--aud-sobre-cor) !important; }
    .aud-sem-atencao { margin: 0 .75rem .75rem; padding: .75rem; border-radius: 10px; display: flex; align-items: center; gap: .5rem; font-size: .78rem; font-weight: 600; }
    .aud-busca { position: relative; margin: 0 .875rem .5rem; }
    .aud-busca i { position: absolute; left: .625rem; top: 50%; transform: translateY(-50%); font-size: 14px; color: var(--cor-texto-claro); pointer-events: none; }
    .aud-busca .form-control { height: 36px; padding-left: 2rem; font-size: .8125rem; }
    .aud-lista-pessoas { overflow-y: auto; overscroll-behavior: contain; padding: .25rem 0 .375rem; border-top: 1px solid var(--cor-borda); }
    .aud-lin { display: flex; align-items: center; gap: .625rem; padding: .45rem .875rem; color: var(--cor-texto); font-size: .8125rem; text-decoration: none; }
    .aud-lin:hover, .aud-lin:focus-visible { background: var(--cor-fundo-escuro); color: var(--cor-texto); }
    .aud-lin[aria-current="true"] { background: var(--aud-destaque-suave); box-shadow: inset 3px 0 0 var(--cor-destaque); }
    .aud-lin-info { flex: 1 1 auto; min-width: 0; }
    .aud-lin-nome { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; }
    .aud-lin-sub { display: block; font-size: .7rem; color: var(--cor-texto-claro); }
    .aud-barrinha { width: 44px; height: 5px; border-radius: 999px; background: var(--cor-borda); overflow: hidden; flex-shrink: 0; }
    .aud-barrinha > span { display: block; height: 100%; background: color-mix(in srgb, var(--cor-destaque) 35%, transparent); }
    .aud-lin[aria-current="true"] .aud-barrinha > span { background: var(--cor-destaque); }
    .aud-neutro { border: 1px solid var(--cor-borda); background: var(--cor-fundo-escuro); color: var(--cor-texto-claro); }
    .aud-vazio-lat { margin: 0; padding: .875rem; font-size: .75rem; color: var(--cor-texto-claro); }
    /* Tela larga: a coluna cabe na altura da janela e a lista de pessoas ocupa o que sobra,
       com rolagem propria. No celular (gaveta) a lista cresce e a gaveta rola inteira. */
    @media (min-width: 992px) {
        #aud-resumo { position: sticky; top: var(--aud-topo); max-height: calc(100vh - var(--aud-topo) - 1rem); display: flex; flex-direction: column; }
        #aud-resumo .offcanvas-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
        #aud-resumo .aud-cartao { flex: 0 0 auto; }
        #aud-resumo .aud-cartao-pessoas { flex: 1 1 auto; min-height: 220px; display: flex; flex-direction: column; }
        #aud-resumo .aud-lista-pessoas { flex: 1 1 auto; min-height: 0; }
    }

    /* Avatar: iniciais da pessoa, ou um icone para o sistema, o suporte e quem nao se identificou */
    .aud-avatar { width: 32px; height: 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: .68rem; font-weight: 700; letter-spacing: .02em; }
    .aud-avatar i { font-size: 14px; }
    .aud-avatar-sm { width: 26px; height: 26px; font-size: .6rem; }
    .aud-avatar-sm i { font-size: 12px; }

    /* ── Linha do tempo ── */
    .aud-etiquetas { display: flex; flex-wrap: wrap; align-items: center; gap: .375rem; }
    .aud-etiqueta { height: 28px; display: inline-flex; align-items: center; gap: .375rem; padding: 0 .5rem 0 .625rem; border: 1px solid var(--aud-destaque-borda); border-radius: 999px; background: var(--aud-destaque-suave); color: var(--cor-destaque); font-size: .75rem; font-weight: 600; text-decoration: none; }
    .aud-etiqueta:hover, .aud-etiqueta:focus-visible { background: var(--aud-destaque-medio); color: var(--cor-destaque); }
    .aud-etiqueta i { font-size: 12px; opacity: .7; }
    .aud-timeline { list-style: none; margin: 0; padding: 0; }
    .aud-grupo { padding: .375rem 1.5rem; border-bottom: 1px solid var(--cor-borda); background: var(--cor-fundo-escuro); font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-item { border-bottom: 1px solid var(--cor-borda); }
    .aud-item.aud-item-atencao { box-shadow: inset 3px 0 0 var(--aud-perigo); }
    .aud-item > details > summary { display: grid; grid-template-columns: 44px 32px minmax(0, 1fr) auto; gap: .75rem; align-items: start; padding: .75rem 1.5rem; cursor: pointer; list-style: none; }
    .aud-item > details > summary::-webkit-details-marker { display: none; }
    .aud-item > details > summary:hover, .aud-item > details[open] > summary { background: var(--cor-fundo-escuro); }
    .aud-item > details > summary:focus-visible { outline: 2px solid var(--cor-destaque); outline-offset: -2px; }
    .aud-hora { padding-top: .3rem; font-size: .78rem; font-weight: 600; line-height: 1.2; color: var(--cor-texto-claro); font-variant-numeric: tabular-nums; }
    .aud-hora-data { display: block; font-size: .68rem; font-weight: 500; }
    .aud-frase { display: block; color: var(--cor-texto); font-size: .8438rem; font-weight: 500; line-height: 1.4; }
    .aud-meta-linha { display: block; margin-top: .125rem; font-size: .75rem; color: var(--cor-texto-claro); }
    .aud-meta-linha i { font-size: 11px; }
    .aud-quem { font-weight: 600; }
    .aud-alertas { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .25rem; max-width: 220px; padding-top: .125rem; }
    .aud-alertas .badge, .aud-subitem .badge, .aud-painel-selos .badge { font-size: .68rem; font-weight: 600; }
    .aud-partida { display: inline-flex; align-items: center; gap: .25rem; margin-left: .25rem; font-style: italic; }
    .aud-detalhe { padding: .25rem 1.5rem 1.25rem calc(1.5rem + 44px + 32px + 1.5rem); background: var(--cor-fundo-escuro); }
    .aud-detalhe-titulo { margin-bottom: .5rem; font-size: .66rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-bloco { padding: .75rem 1rem; border: 1px solid var(--cor-borda); border-radius: 8px; background: var(--cor-fundo); }
    .aud-mudancas { width: 100%; font-size: .8125rem; }
    .aud-mudancas th { padding: 0 .5rem .35rem; font-size: .66rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-mudancas td { padding: .4rem .5rem; border-top: 1px solid var(--cor-borda); vertical-align: top; word-break: break-word; }
    .aud-mudancas td:first-child { width: 28%; font-weight: 600; color: var(--cor-texto); }
    .aud-antes { color: var(--cor-texto-claro); }
    .aud-depois { font-weight: 600; color: var(--cor-texto); }
    .aud-subitens { list-style: none; margin: 0; padding: 0; }
    .aud-subitem { padding: .6rem 0; border-top: 1px dashed var(--cor-borda); }
    .aud-subitem:first-child { padding-top: 0; border-top: 0; }
    .aud-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: .75rem 1.25rem; margin: 0; }
    .aud-meta dt { font-size: .66rem; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--cor-texto-claro); }
    .aud-meta dd { margin: .1rem 0 0; font-size: .8125rem; color: var(--cor-texto); overflow-wrap: anywhere; }
    .aud-meta .aud-meta-largo { grid-column: 1 / -1; }
    .aud-rodape-lista { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .5rem 1rem; padding: 1rem; font-size: .75rem; color: var(--cor-texto-claro); }
    .aud-rodape-lista p { margin: 0; }
    .aud-vazio-icone { width: 72px; height: 72px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--aud-destaque-anel); }
    .aud-vazio-icone i { font-size: 30px; color: var(--cor-destaque); }
    /* Tela larga: a lista rola dentro do cartao (o cabecalho do grupo gruda no topo dela) e
       cabe na altura da janela quando a pagina rola ate o cartao. */
    @media (min-width: 992px) {
        .aud-rolagem { max-height: max(360px, calc(100vh - var(--aud-topo) - 1rem - 60px)); overflow-y: auto; overscroll-behavior: contain; }
        .aud-grupo { position: sticky; top: 0; z-index: 1; }
    }
    @media (max-width: 767.98px) {
        .aud-item > details > summary { grid-template-columns: 32px minmax(0, 1fr); gap: .625rem; padding: .75rem 1rem; }
        .aud-alertas { grid-column: 2; justify-content: flex-start; max-width: none; }
        .aud-detalhe { padding: .25rem 1rem 1rem; }
        .aud-grupo { padding: .375rem 1rem; }
        .aud-mudancas td:first-child { width: auto; }
    }

    /* Com o JS da tela: o detalhe vai para o painel, a frase cabe em duas linhas (a inteira
       esta no painel) e a acao escolhida fica marcada. */
    .aud-js .aud-frase { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; }
    .aud-js .aud-item.aud-item-escolhida > details > summary { background: var(--aud-destaque-suave); }
    .aud-carregando { display: inline-flex; align-items: center; gap: .5rem; }
    .aud-girando { width: 16px; height: 16px; border-radius: 50%; border: 2px solid var(--aud-destaque-borda); border-top-color: var(--cor-destaque); animation: aud-girar .8s linear infinite; }
    @keyframes aud-girar { to { transform: rotate(360deg); } }
    .aud-falha { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .5rem .75rem; color: var(--aud-perigo-texto); font-weight: 600; text-align: center; }

    /* ── Painel de detalhe ── */
    .aud-painel .offcanvas-body { flex-direction: column; }
    .aud-painel-vazio { padding: 3rem 1.5rem; text-align: center; font-size: .8125rem; color: var(--cor-texto-claro); }
    .aud-painel-vazio i { display: block; margin-bottom: .75rem; font-size: 28px; color: var(--cor-icone); }
    .aud-painel-cab { margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--cor-borda); }
    .aud-painel-quem { display: flex; align-items: center; gap: .625rem; }
    .aud-painel-quem .aud-meta-linha { margin: 0; line-height: 1.4; }
    .aud-painel-frase { margin: .75rem 0 0; font-size: .9375rem; font-weight: 600; line-height: 1.45; color: var(--cor-texto); overflow-wrap: anywhere; }
    .aud-painel-selos { display: flex; flex-wrap: wrap; gap: .25rem; margin-top: .625rem; }
    .aud-painel .aud-detalhe { padding: 0; background: none; }
    .aud-painel .aud-mudancas td { word-break: normal; overflow-wrap: break-word; }
    .aud-painel .aud-mudancas td:first-child { width: 36%; }
    .aud-painel .aud-meta { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    @media (min-width: 1400px) {
        /* Terceira coluna: gruda no topo e rola por dentro quando o detalhe e longo. */
        #aud-painel { position: sticky; top: var(--aud-topo); }
        #aud-painel .aud-cartao { max-height: calc(100vh - var(--aud-topo) - 1rem); }
        #aud-painel [data-painel-conteudo] { min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
    }
    @media (max-width: 1399.98px) { .aud-painel .aud-cartao { border: 0; box-shadow: none; } }

    @media (prefers-reduced-motion: reduce) {
        .aud-girando { animation: none; }
        .aud-tela .offcanvas-lg, .aud-tela .offcanvas-xxl, .aud-tela .modal-backdrop { transition: none !important; }
        .aud-rolagem, .aud-lista-pessoas { scroll-behavior: auto; }
    }
</style>
@endpush

@section('content')
    <div class="aud-tela" data-auditoria>
        @include('auditoria::_barra')

        <div class="aud-grade">
            @include('auditoria::_resumo-lateral')
            @include('auditoria::_linha-do-tempo')
            @include('auditoria::_painel-detalhe')
        </div>
    </div>
@endsection

@push('js')
    @vite('resources/js/auditoria.js')
@endpush
