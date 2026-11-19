@extends('layouts.app')

@section('titulo', 'Auditoria - Meu Negócio')
@section('titulo-pagina', 'Auditoria')
@section('breadcrumb')
    <li class="breadcrumb-item">Administração</li>
    <li class="breadcrumb-item active">Auditoria</li>
@endsection

{{--
    Relatorio diario da auditoria (so o Admin). Le de cima para baixo como o dono pensa:
    que dia e este -> recorte (filtros) -> quanto aconteceu -> o que merece atencao e quem fez
    -> a linha do tempo, com o detalhe de cada acao.

    Sem JS proprio: o detalhe abre com <details> nativo, os filtros e a navegacao sao links
    GET, e o seletor de data usa o `data-submeter-ao-mudar` global (CSP com nonce, ADR-0023).
--}}
@php
    use Carbon\CarbonImmutable;

    $data = CarbonImmutable::createFromFormat('!Y-m-d', $dia)->locale('pt_BR');
    $ehHoje = $dia === $hoje;
    $diaAnterior = $data->subDay()->toDateString();
    $proximoDia = $ehHoje ? null : $data->addDay()->toDateString();
    $variasUnidades = $unidades->count() > 1;

    // Links da tela: o dia e os filtros vao sempre juntos, nesta ordem. `$troca` muda um
    // parametro (null tira o filtro). O cursor nunca entra: mudar o recorte volta ao topo.
    $parametrosDaTela = fn (array $troca = []): array => array_filter(
        array_merge(['dia' => $dia, 'pessoa' => null, 'unidade' => null, 'categoria' => null, 'modulo' => null], $filtros->parametros(), $troca),
        fn ($valor) => $valor !== null && $valor !== '',
    );
    $urlTela = fn (array $troca = []): string => route('auditoria.index', $parametrosDaTela($troca));
@endphp

@push('css')
<style>
    /* Cabecalho do dia */
    .aud-dia { min-width: 200px; }
    .aud-dia-semana { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--cor-texto-claro); }
    .aud-dia-data { font-size: 1.05rem; font-weight: 700; color: var(--cor-texto); line-height: 1.3; }
    .aud-nav-dia { display: inline-flex; align-items: center; white-space: nowrap; }
    .aud-nav-dia i { font-size: 16px; }
    .aud-data-input { width: 170px; }
    /* Tudo na faixa do dia com a mesma altura dos campos do tema (o mn-admin.css ja faz isso
       com os botoes filhos diretos de .d-flex.gap-2; o do dropdown e o campo de data, nao). */
    .aud-cabecalho .dropdown > .btn, .aud-cabecalho .aud-data-input { min-height: calc(3rem + 2px); }
    .dropdown .dropdown-menu.aud-exportar { width: 360px; max-width: calc(100vw - 2rem); }
    .aud-exportar .form-control { padding: .55rem .65rem; font-size: .8125rem; }

    /* Cards de resumo (mesmo desenho dos KPIs do inicio) */
    .aud-kpi-rotulo { font-size: .72rem; font-weight: 600; color: var(--cor-texto-claro); text-transform: uppercase; letter-spacing: .04em; }
    .aud-kpi-valor { font-size: 1.75rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .aud-kpi-nota { font-size: .78rem; color: var(--cor-texto-claro); }
    .aud-kpi-icone { width: 44px; height: 44px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .aud-kpi-icone i { font-size: 18px; }

    /* Avatar: iniciais da pessoa, ou um icone para o sistema, o suporte e quem nao se identificou */
    .aud-avatar { width: 36px; height: 36px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: .72rem; font-weight: 700; letter-spacing: .02em; }
    .aud-avatar i { font-size: 15px; }
    .aud-avatar-sm { width: 26px; height: 26px; font-size: .62rem; }
    .aud-avatar-sm i { font-size: 12px; }

    /* Pontos de atencao */
    .aud-pontos.com-pontos { border-top: 3px solid var(--bs-danger, #ea4d4d); }
    .aud-tipos { display: flex; flex-wrap: wrap; gap: .35rem; align-items: center; }
    .aud-pontos-lista { list-style: none; margin: 0; padding: 0; }
    .aud-ponto { display: flex; align-items: flex-start; gap: .75rem; padding: .7rem 0; border-bottom: 1px dashed var(--cor-borda); }
    .aud-ponto:first-child { padding-top: 0; }
    .aud-ponto:last-child { border-bottom: 0; padding-bottom: 0; }
    .aud-ponto-icone { width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .aud-ponto-icone i { font-size: 15px; }
    .aud-tudo-certo { display: flex; align-items: center; gap: .875rem; }
    .aud-tudo-certo .aud-kpi-icone { width: 40px; height: 40px; }

    /* Por pessoa */
    .aud-chips { display: flex; flex-wrap: wrap; gap: .5rem; }
    .aud-chip { display: inline-flex; align-items: center; gap: .5rem; padding: .25rem .4rem .25rem .25rem; border: 1px solid var(--cor-borda); border-radius: 999px; background: var(--cor-fundo); color: var(--cor-texto); font-size: .8125rem; font-weight: 600; text-decoration: none; transition: border-color .15s ease, background-color .15s ease, color .15s ease; }
    .aud-chip:hover, .aud-chip:focus-visible { border-color: var(--cor-destaque); color: var(--cor-destaque); }
    .aud-chip.ativo { border-color: var(--cor-destaque); background: rgba(52, 84, 209, .08); color: var(--cor-destaque); }
    .aud-chip-contagem { min-width: 24px; padding: .1rem .45rem; border-radius: 999px; background: var(--cor-fundo-escuro); color: var(--cor-texto); font-size: .72rem; font-weight: 700; text-align: center; font-variant-numeric: tabular-nums; }
    .aud-chip.aud-chip-limpar { padding-left: .75rem; padding-right: .75rem; color: var(--cor-texto-claro); }

    /* Linha do tempo */
    .aud-timeline { list-style: none; margin: 0; padding: 0; }
    .aud-item { border-bottom: 1px solid var(--cor-borda); }
    .aud-item:last-child { border-bottom: 0; }
    .aud-item.aud-item-atencao { box-shadow: inset 3px 0 0 var(--bs-danger, #ea4d4d); }
    .aud-item > details > summary {
        display: grid; grid-template-columns: 52px 36px minmax(0, 1fr) 20px; gap: .875rem; align-items: start;
        padding: .95rem 1.5rem; cursor: pointer; list-style: none;
    }
    .aud-item > details > summary::-webkit-details-marker { display: none; }
    .aud-item > details > summary:hover { background: var(--cor-fundo-escuro); }
    .aud-item > details > summary:focus-visible { outline: 2px solid var(--cor-destaque); outline-offset: -2px; }
    .aud-item > details[open] > summary { background: var(--cor-fundo-escuro); }
    .aud-hora { padding-top: .5rem; font-size: .8125rem; font-weight: 600; color: var(--cor-texto-claro); font-variant-numeric: tabular-nums; }
    .aud-quem { display: block; font-size: .75rem; font-weight: 600; color: var(--cor-texto-claro); }
    .aud-frase { display: block; color: var(--cor-texto); font-size: .875rem; font-weight: 500; line-height: 1.45; }
    .aud-selos { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem; margin-top: .45rem; }
    .aud-selos .badge, .aud-tipos .badge, .aud-ponto .badge { font-size: .7rem; font-weight: 600; }
    .aud-selos .badge.bg-soft-secondary { border: 1px solid var(--cor-borda); }
    .aud-partida { display: inline-flex; align-items: center; gap: .25rem; font-size: .72rem; font-style: italic; color: var(--cor-texto-claro); }
    .aud-chevron { padding-top: .5rem; color: var(--cor-icone); transition: transform .15s ease; }
    .aud-item > details[open] > summary .aud-chevron { transform: rotate(90deg); }
    .aud-detalhe { padding: .25rem 1.5rem 1.25rem calc(1.5rem + 52px + 36px + 1.75rem); background: var(--cor-fundo-escuro); }
    .aud-detalhe-titulo { margin-bottom: .5rem; font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--cor-texto-claro); }
    .aud-bloco { padding: .75rem 1rem; border: 1px solid var(--cor-borda); border-radius: 8px; background: var(--cor-fundo); }
    .aud-mudancas { width: 100%; font-size: .8125rem; }
    .aud-mudancas th { padding: 0 .5rem .35rem; font-size: .68rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--cor-texto-claro); }
    .aud-mudancas td { padding: .4rem .5rem; border-top: 1px solid var(--cor-borda); vertical-align: top; word-break: break-word; }
    .aud-mudancas td:first-child { width: 28%; font-weight: 600; color: var(--cor-texto); }
    .aud-antes { color: var(--cor-texto-claro); }
    .aud-depois { font-weight: 600; color: var(--cor-texto); }
    .aud-subitens { list-style: none; margin: 0; padding: 0; }
    .aud-subitem { padding: .6rem 0; border-top: 1px dashed var(--cor-borda); }
    .aud-subitem:first-child { padding-top: 0; border-top: 0; }
    .aud-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: .75rem 1.25rem; margin: 0; }
    .aud-meta dt { font-size: .68rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--cor-texto-claro); }
    .aud-meta dd { margin: .1rem 0 0; font-size: .8125rem; color: var(--cor-texto); overflow-wrap: anywhere; }
    .aud-meta .aud-meta-largo { grid-column: 1 / -1; }
    .aud-vazio-icone { width: 72px; height: 72px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: rgba(52, 84, 209, .1); }
    .aud-vazio-icone i { font-size: 30px; color: var(--cor-destaque); }

    @media (max-width: 767.98px) {
        .aud-cabecalho-dia, .aud-cabecalho-acoes { width: 100%; }
        .aud-cabecalho-acoes form { flex: 1 1 auto; }
        .aud-cabecalho-acoes .aud-data-input { width: 100%; }
        .aud-item > details > summary { grid-template-columns: 36px minmax(0, 1fr) 16px; gap: .75rem; padding: .875rem 1rem; }
        .aud-detalhe { padding: .25rem 1rem 1rem; }
        .aud-dia { min-width: 0; }
        .aud-mudancas td:first-child { width: auto; }
    }
</style>
@endpush

@section('content')
    @include('auditoria::_cabecalho')
    @include('auditoria::_filtros')
    @include('auditoria::_resumo')

    @if($resumo->operacoes > 0)
        <div class="row g-3">
            <div class="col-xl-7">
                @include('auditoria::_pontos')
            </div>
            <div class="col-xl-5">
                @include('auditoria::_por-pessoa')
            </div>
        </div>
    @endif

    @include('auditoria::_linha-do-tempo')
@endsection
