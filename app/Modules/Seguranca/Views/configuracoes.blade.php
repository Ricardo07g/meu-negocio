@extends('layouts.app')

@section('titulo', 'Configurações de segurança - Meu Negócio')
@section('titulo-pagina', 'Configurações')
@section('breadcrumb')
    <li class="breadcrumb-item">Administração</li>
    <li class="breadcrumb-item">Segurança</li>
    <li class="breadcrumb-item active">Configurações</li>
@endsection

{{--
    Seguranca > Configuracoes (spec 8.1), so o Admin da rede. Esquerda: medidor com a nota, o nivel
    e "O que falta". Direita: um item do catalogo por linha, com o (i) que abre os detalhes na
    propria linha e a chave (switch) — ou o cadeado, para item sempre ativo.

    Ganchos do JS da tela (resources/js/seguranca-configuracoes.js), que liga a janela do codigo e
    o (i) — e o botao `button[data-pedir-troca-senha][data-url][data-total]` do pedido de troca: raiz `[data-configuracoes-seguranca][data-url-base]`; cada chave
    `button.chave-seguranca[role=switch][aria-checked][data-chave][data-nome][data-peso]` com
    `data-o-que-muda` (o que a janela de ligar mostra: num item com modos, so o modo gravado) e
    `data-sem-isso` em JSON (`disabled` quando o Admin nao tem 2FA); na raiz, `data-restantes` e
    `data-limite-tentativas` (o contador da conta, para a janela abrir dizendo quanto resta); cada (i)
    `button[data-detalhe-seguranca][aria-expanded][aria-controls]`, painel com `hidden`. A janela
    do codigo e o SweetAlert do tema, montado pelo JS (estilo `.seg-janela*` abaixo). Item com modos:
    `fieldset[data-modos-seguranca][data-chave][data-modo-atual]` com radios `input[type=radio][data-rotulo][data-efeito][data-pergunta]` (e, num item com alerta dos modos,
    `[data-alerta]` — bloco vermelho antes do efeito — e `[data-botao]`, o texto do confirmar)
    (os textos vem do item: `ItemComModos`).
    CSP com nonce (ADR-0023): nenhum script inline aqui.
--}}
@php
    // O contador fala da nota: item opcional (fora dela, ADR-0037) nao entra — senao a rede com 100
    // pontos leria "4 de 5 ativas", como se faltasse algo.
    $daNota = array_filter($itens, fn (array $item): bool => ! $item['opcional']);
    $ativas = count(array_filter($daNota, fn (array $item): bool => $item['ativo']));
@endphp

@push('css')
<style>
    /* Verde/ambar/vermelho do nivel vem de NivelDeSeguranca::cor() (contraste sobre fundo claro);
       no tema escuro, o tom claro de cada um. */
    .seg-config { --seg-ok: #0f6b37; }
    html.app-skin-dark .seg-config { --seg-ok: #47cd89; }
    html.app-skin-dark .seg-medidor[data-nivel="basica"] { --seg-cor: #f97066 !important; }
    html.app-skin-dark .seg-medidor[data-nivel="boa"] { --seg-cor: #fdb022 !important; }
    html.app-skin-dark .seg-medidor[data-nivel="forte"],
    html.app-skin-dark .seg-medidor[data-nivel="excelente"] { --seg-cor: #47cd89 !important; }

    .seg-arco { display: block; width: 100%; max-width: 240px; height: auto; margin: 0 auto; }
    .seg-arco-fundo { stroke: var(--cor-borda); }
    .seg-arco-nota { stroke: var(--seg-cor); }
    .seg-nivel { margin: -.5rem 0 0; font-size: 1.375rem; font-weight: 800; color: var(--seg-cor); }
    .seg-escala { display: flex; justify-content: space-between; margin: .5rem .75rem 0; font-size: 12px; color: var(--cor-texto-muted); }
    .seg-falta { margin-top: 1.25rem; padding-top: 1rem; border-top: 1px solid var(--cor-borda); font-size: 13px; }
    .seg-falta li + li { margin-top: .375rem; }
    .seg-rotulo { margin-bottom: .375rem; font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--cor-texto-muted); }
    .seg-peso { font-size: 12px; color: var(--cor-texto-muted); white-space: nowrap; }

    .seg-item { padding: 1rem 1.25rem; border-bottom: 1px solid var(--cor-borda); }
    .seg-item:last-child { border-bottom: 0; }
    .seg-meio { flex: 1; min-width: 0; }
    .seg-lado { display: flex; flex-direction: column; align-items: flex-end; gap: .5rem; flex-shrink: 0; }
    .seg-icone { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 36px; height: 36px; border-radius: 10px; font-size: 16px; }
    .seg-icone-inativo { background: var(--cor-fundo-hover); color: var(--cor-texto-claro); }
    .seg-icone-ativo { background: color-mix(in srgb, var(--seg-ok) 14%, transparent); color: var(--seg-ok); }
    .seg-icone-sempre { background: color-mix(in srgb, var(--cor-destaque) 12%, transparent); color: var(--cor-destaque); }
    .seg-icone-alerta { background: #fdeded; color: #b42318; }
    html.app-skin-dark .seg-icone-alerta { background: rgba(240, 68, 56, .15); color: #f97066; }
    .seg-emergencia { border-color: #f5d0cc; }
    .seg-emergencia .seg-meio { min-width: 260px; }
    .seg-pedido { padding: .75rem .875rem; border-radius: 10px; background: #fff4e0; border: 1px solid #f4e3c4; color: #7a4a00; font-size: 13px; line-height: 1.5; }
    html.app-skin-dark .seg-pedido { background: rgba(253, 176, 34, .12); border-color: rgba(253, 176, 34, .3); color: #fdb022; }
    .seg-pedido-barra { height: 8px; margin: .5rem 0; background: #f4e3c4; }

    .seg-info { width: 22px; height: 22px; padding: 0; border: 1px solid var(--cor-borda); border-radius: 50%; background: transparent; color: var(--cor-destaque); font: italic 800 12px/1 Georgia, serif; }
    .seg-info[aria-expanded="true"] { border-color: var(--cor-destaque); background: var(--cor-destaque); color: #fff; }

    .chave-seguranca { position: relative; width: 44px; height: 24px; padding: 0; border: 0; border-radius: 999px; background: #cbd2dc; transition: background-color .15s; }
    .chave-seguranca::after { content: ""; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; box-shadow: 0 1px 2px rgba(0, 0, 0, .2); transition: left .15s; }
    .chave-seguranca[aria-checked="true"] { background: var(--seg-ok); }
    .chave-seguranca[aria-checked="true"]::after { left: 23px; }
    .chave-seguranca:disabled { opacity: .45; cursor: not-allowed; }
    .chave-seguranca:focus-visible,
    .seg-info:focus-visible { outline: 3px solid color-mix(in srgb, var(--cor-destaque) 35%, transparent); outline-offset: 2px; }
    .seg-trava { display: inline-flex; align-items: center; gap: .25rem; font-size: 12px; color: var(--cor-texto-muted); }

    .seg-modos { margin: .75rem 0 0 3.25rem; padding: .625rem .875rem; border: 1px solid var(--cor-borda); border-radius: 10px; min-width: 0; }
    .seg-modos .seg-rotulo { float: none; width: auto; padding: 0; }
    .seg-modo { display: flex; align-items: flex-start; gap: .625rem; padding: .375rem 0; font-size: 13.5px; cursor: pointer; }
    .seg-modo input { margin-top: .2rem; flex-shrink: 0; }
    .seg-modo small { display: block; font-size: 12px; color: var(--cor-texto-muted); }
    .seg-modo:has(input:disabled) { cursor: not-allowed; opacity: .6; }
    .seg-modos-aviso { margin: .25rem 0 0; font-size: 12px; color: var(--cor-texto-muted); }
    /* Opcoes curtas (o periodo da troca de senha): lado a lado, como pilulas. */
    .seg-modos-em-linha .seg-modos-opcoes { display: flex; flex-wrap: wrap; gap: .5rem; padding-top: .25rem; }
    .seg-modos-em-linha .seg-modo { align-items: center; padding: .375rem .75rem; border: 1px solid var(--cor-borda); border-radius: 8px; font-weight: 600; }
    .seg-modos-em-linha .seg-modo:has(input:checked) { border-color: var(--cor-destaque); background: color-mix(in srgb, var(--cor-destaque) 10%, transparent); color: var(--cor-destaque); }
    .seg-modos-em-linha .seg-modo input { margin-top: 0; }
    .seg-ajustes .seg-modos + .seg-modos { margin-top: .5rem; }
    .seg-ajustes > .seg-modos-aviso { margin: .5rem 0 0 3.25rem; }
    @media (max-width: 767.98px) { .seg-modos, .seg-ajustes > .seg-modos-aviso { margin-left: 0; } }

    .seg-detalhe { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .875rem; margin: .75rem 0 0 3.25rem; padding: .75rem .875rem; border: 1px solid var(--cor-borda); border-radius: 10px; background: var(--cor-fundo-escuro); font-size: 12.5px; line-height: 1.55; }
    .seg-detalhe[hidden] { display: none; }
    @media (max-width: 767.98px) {
        .seg-detalhe { grid-template-columns: 1fr; margin-left: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        .chave-seguranca, .chave-seguranca::after { transition: none; }
    }

    /* Janela do codigo (SweetAlert do tema, montada pelo JS da tela). */
    .seg-janela .seg-janela-corpo { text-align: left; font-size: 14px; }
    .seg-janela .seg-janela-efeito { margin: 0 0 1rem; padding: .625rem .75rem; border-radius: 8px; background: var(--cor-fundo-escuro); color: var(--cor-texto); font-size: 13.5px; line-height: 1.55; }
    .seg-janela .seg-janela-alerta { margin: 0 0 .75rem; padding: .625rem .75rem; border-radius: 8px; background: #fdecea; border: 1px solid #f9c5c0; color: #b42318; font-size: 13.5px; font-weight: 600; line-height: 1.55; }
    html.app-skin-dark .seg-janela .seg-janela-alerta { background: rgba(240, 68, 56, .15); border-color: rgba(240, 68, 56, .35); color: #f97066; }
    .seg-janela .seg-janela-rotulo { display: block; margin-bottom: .375rem; font-size: 13px; font-weight: 600; color: var(--cor-texto); }
    .seg-janela .seg-janela-ajuda { margin: .375rem 0 0; font-size: 12px; line-height: 1.45; color: var(--cor-texto-muted); }
    .seg-janela .swal2-validation-message { justify-content: flex-start; background: #fdecea; color: #b42318; font-size: 13px; font-weight: 400; text-align: left; }
    html.app-skin-dark .seg-janela .swal2-validation-message { background: rgba(240, 68, 56, .15); color: #f97066; }
    .seg-janela .seg-janela-quando { margin: 0 0 1rem; padding: 0; border: 0; min-width: 0; }
    .seg-janela .seg-janela-quando .seg-modo { margin-bottom: .5rem; padding: .5rem .75rem; border: 1px solid var(--cor-borda); border-radius: 10px; }
    .seg-janela .seg-janela-quando .seg-modo:has(input:checked) { border-color: var(--cor-destaque); background: color-mix(in srgb, var(--cor-destaque) 8%, transparent); }
    .swal2-popup .swal2-icon.swal2-warning.seg-janela-icone-desligar { border-color: #f5b3ad; color: #d6473b; }
</style>
@endpush

@push('js')
    @vite('resources/js/seguranca-configuracoes.js')
@endpush

@section('content')
    <div class="seg-config" data-configuracoes-seguranca data-url-base="{{ url('seguranca/configuracoes') }}"
         data-restantes="{{ $restantes }}" data-limite-tentativas="{{ $limiteDeTentativas }}">
        @unless($podeAlterar)
            <div class="alert alert-warning d-flex flex-wrap align-items-center gap-3 mb-4" role="status">
                <i class="feather-lock fs-4 flex-shrink-0" aria-hidden="true"></i>
                <div class="flex-grow-1" id="seg-so-leitura">
                    <strong>Só leitura.</strong> Para mudar as configurações de segurança, ative a verificação em
                    duas etapas na sua conta. Cada mudança aqui pede o código do aplicativo; a senha não vale.
                </div>
                <a href="{{ route('perfil.index', ['aba' => 'seguranca']) }}" class="btn btn-primary btn-sm">
                    <i class="feather-shield me-2" aria-hidden="true"></i>Ativar no Meu Perfil
                </a>
            </div>
        @endunless

        <div class="row g-4 align-items-start">
            {{-- Nota da rede --}}
            <div class="col-lg-5 col-xl-4">
                <div class="card mb-0">
                    <div class="card-body text-center seg-medidor" data-nivel="{{ $nivel->value }}" style="--seg-cor: {{ $nivel->cor() }};">
                        <svg class="seg-arco" viewBox="0 0 240 140" aria-hidden="true" focusable="false">
                            <path class="seg-arco-fundo" d="M20 120 A100 100 0 0 1 220 120" fill="none" stroke-width="18" stroke-linecap="round" />
                            <path class="seg-arco-nota" d="M20 120 A100 100 0 0 1 220 120" fill="none" stroke-width="18" stroke-linecap="round"
                                  pathLength="100" stroke-dasharray="{{ $nota }} 100" />
                        </svg>
                        <p class="seg-nivel">{{ $nivel->rotulo() }}</p>
                        <p class="fs-13 text-muted mb-0">{{ $nota }} de 100 pontos</p>
                        <div class="seg-escala" aria-hidden="true">
                            <span>Básica</span><span>Boa</span><span>Forte</span><span>Excelente</span>
                        </div>

                        <div class="seg-falta text-start">
                            <h6 class="seg-rotulo">O que falta</h6>
                            @if(count($faltam) > 0)
                                <ul class="mb-0 ps-3">
                                    @foreach($faltam as $falta)
                                        <li>
                                            Ativar <strong>{{ \Illuminate\Support\Str::lcfirst($falta->nome()) }}</strong>
                                            <span class="seg-peso">+{{ $falta->peso() }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="mb-0">Tudo ativo. Sua rede está no nível máximo.</p>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- Itens do catalogo --}}
            <div class="col-lg-7 col-xl-8">
                <div class="card mb-0">
                    <div class="card-header d-flex align-items-center justify-content-between gap-2">
                        <h5 class="card-title mb-0">Configurações da rede</h5>
                        <span class="seg-peso">{{ $ativas }} de {{ count($daNota) }} ativas</span>
                    </div>
                    <ul class="list-unstyled mb-0">
                        @foreach($itens as $item)
                            @php
                                $painel = 'seg-detalhe-'.$item['chave'];
                                $estado = $item['sempreAtivo'] ? 'sempre' : ($item['ativo'] ? 'ativo' : 'inativo');
                            @endphp
                            <li class="seg-item">
                                <div class="d-flex align-items-start gap-3">
                                    <span class="seg-icone seg-icone-{{ $estado }}" aria-hidden="true"><i class="{{ $item['icone'] }}"></i></span>

                                    <div class="seg-meio">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <span class="fw-semibold">{{ $item['nome'] }}</span>
                                            @if($item['sempreAtivo'])
                                                <span class="badge bg-soft-primary text-primary">Sempre ativa</span>
                                            @elseif($item['ativo'])
                                                <span class="badge bg-soft-success text-success">Ativa</span>
                                            @else
                                                <span class="badge bg-soft-secondary text-secondary">Inativa</span>
                                            @endif
                                            <button type="button" class="seg-info" data-detalhe-seguranca aria-expanded="false"
                                                    aria-controls="{{ $painel }}" aria-label="Mais detalhes sobre {{ $item['nome'] }}">i</button>
                                        </div>
                                        <p class="fs-12 text-muted mb-0 mt-1">{{ $item['descricao'] }}</p>
                                    </div>

                                    <div class="seg-lado">
                                        @if($item['opcional'])
                                            <span class="seg-peso">Opcional: não muda a nota</span>
                                        @else
                                            <span class="seg-peso">+{{ $item['peso'] }} pts</span>
                                        @endif
                                        @if($item['sempreAtivo'])
                                            <span class="seg-trava"><i class="feather-lock" aria-hidden="true"></i> padrão</span>
                                        @else
                                            <button type="button" class="chave-seguranca" role="switch"
                                                    aria-checked="{{ $item['ativo'] ? 'true' : 'false' }}"
                                                    aria-label="{{ $item['nome'] }}"
                                                    data-chave="{{ $item['chave'] }}"
                                                    data-nome="{{ $item['nome'] }}"
                                                    data-peso="{{ $item['peso'] }}"
                                                    @if($item['opcional']) data-opcional @endif
                                                    data-o-que-muda='@json($item['oQueMudaAoLigar'])'
                                                    data-sem-isso='@json($item['semIsso'])'
                                                    @unless($podeAlterar) disabled aria-describedby="seg-so-leitura" title="Ative a verificação em duas etapas na sua conta para mudar" @endunless></button>
                                        @endif
                                    </div>
                                </div>

                                @if($item['modos'] !== null)
                                    @php
                                        $modosLiberados = $podeAlterar && $item['ativo'];
                                        // Sem explicacao em nenhuma opcao (o periodo da troca de senha): lado a lado.
                                        $emLinha = collect($item['modos'])->every(fn (array $opcao): bool => $opcao['explicacao'] === '');
                                    @endphp
                                    <fieldset class="seg-modos @if($emLinha) seg-modos-em-linha @endif" data-modos-seguranca data-chave="{{ $item['chave'] }}" data-nome="{{ $item['nome'] }}"
                                              data-modo-atual="{{ $item['modo'] }}" @unless($item['ativo']) aria-describedby="seg-modos-aviso-{{ $item['chave'] }}" @endunless>
                                        <legend class="seg-rotulo">{{ $item['legendaDosModos'] }}</legend>
                                        <div class="seg-modos-opcoes">
                                            @foreach($item['modos'] as $valor => $opcao)
                                                <label class="seg-modo">
                                                    <input type="radio" name="modo-{{ $item['chave'] }}" value="{{ $valor }}"
                                                           data-rotulo="{{ $opcao['rotulo'] }}" data-efeito="{{ $opcao['efeito'] }}" data-pergunta="{{ $opcao['pergunta'] }}"
                                                           @if($opcao['alerta']) data-alerta="{{ $opcao['alerta'] }}" @endif
                                                           @if($opcao['botao']) data-botao="{{ $opcao['botao'] }}" @endif
                                                           @checked($item['modo'] === (string) $valor) @disabled(! $modosLiberados)>
                                                    <span>{{ $opcao['rotulo'] }} @if($opcao['explicacao'] !== '')<small>{{ $opcao['explicacao'] }}</small>@endif</span>
                                                </label>
                                            @endforeach
                                        </div>
                                        @unless($item['ativo'])
                                            <p class="seg-modos-aviso" id="seg-modos-aviso-{{ $item['chave'] }}">{{ $item['avisoDosModosDesligados'] }}</p>
                                        @endunless
                                        @if($item['ativo'] && $item['avisoDosModos'])
                                            <div class="seg-pedido mt-2" role="note">
                                                <i class="feather-alert-triangle me-1" aria-hidden="true"></i>
                                                <strong>Mudar o prazo cancela todas as autorizações.</strong>
                                                {{ $item['avisoDosModos'] }}
                                            </div>
                                        @endif
                                    </fieldset>
                                @endif

                                {{-- Varias escolhas (ADR-0038, Confirmacao de identidade): um grupo por escolha. O JS
                                     abre a janela do codigo ao mudar uma; cancelar volta ao `data-valor-atual`. --}}
                                @if($item['ajustes'] !== null)
                                    @php $ajustesLiberados = $podeAlterar && $item['ativo']; @endphp
                                    <div class="seg-ajustes" data-ajustes-seguranca data-chave="{{ $item['chave'] }}"
                                         @unless($item['ativo']) aria-describedby="seg-ajustes-aviso-{{ $item['chave'] }}" @endunless>
                                        @foreach($item['ajustes'] as $ajuste)
                                            <fieldset class="seg-modos @if($ajuste->emLinha) seg-modos-em-linha @endif"
                                                      data-ajuste="{{ $ajuste->chave }}" data-tipo="{{ $ajuste->tipo }}" data-valor-atual='@json($ajuste->valor)'>
                                                <legend class="seg-rotulo">{{ $ajuste->legenda }}</legend>
                                                <div class="seg-modos-opcoes">
                                                    @foreach($ajuste->opcoes as $valor => $opcao)
                                                        <label class="seg-modo">
                                                            <input type="{{ $ajuste->tipo === \App\Modules\Seguranca\Configuracoes\AjusteDoItem::CAIXAS ? 'checkbox' : 'radio' }}"
                                                                   name="ajuste-{{ $item['chave'] }}-{{ $ajuste->chave }}" value="{{ $valor }}" data-rotulo="{{ $opcao['rotulo'] }}"
                                                                   data-pergunta="{{ $opcao['pergunta'] }}" data-efeito="{{ $opcao['efeito'] }}"
                                                                   @isset($opcao['perguntaAoDesmarcar']) data-pergunta-desmarcar="{{ $opcao['perguntaAoDesmarcar'] }}" data-efeito-desmarcar="{{ $opcao['efeitoAoDesmarcar'] }}" @endisset
                                                                   @checked($ajuste->marcada((string) $valor))
                                                                   @disabled(! $ajustesLiberados || in_array((string) $valor, $ajuste->desabilitadas, true))>
                                                            <span>{{ $opcao['rotulo'] }} @if($opcao['explicacao'] !== '')<small>{{ $opcao['explicacao'] }}</small>@endif</span>
                                                        </label>
                                                    @endforeach
                                                </div>
                                                @if($ajuste->ajuda)
                                                    <p class="seg-modos-aviso">{{ $ajuste->ajuda }}</p>
                                                @endif
                                                @if($ajustesLiberados && $ajuste->motivoDasDesabilitadas)
                                                    <p class="seg-modos-aviso">{{ $ajuste->motivoDasDesabilitadas }}</p>
                                                @endif
                                            </fieldset>
                                        @endforeach
                                        @unless($item['ativo'])
                                            <p class="seg-modos-aviso" id="seg-ajustes-aviso-{{ $item['chave'] }}">{{ $item['avisoDosAjustesDesligados'] }}</p>
                                        @endunless
                                    </div>
                                @endif

                                <div class="seg-detalhe" id="{{ $painel }}" hidden>
                                    <div>
                                        <h6 class="seg-rotulo">O que muda para a equipe</h6>
                                        <ul class="mb-0 ps-3">
                                            @foreach($item['oQueMuda'] as $mudanca)
                                                <li>{{ $mudanca }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                    <div>
                                        <h6 class="seg-rotulo">Sem isso</h6>
                                        <p class="mb-0">{{ $item['semIsso'] }}</p>
                                    </div>
                                    <div>
                                        <h6 class="seg-rotulo">Como funciona</h6>
                                        <p class="mb-0">{{ $item['comoFunciona'] }}</p>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>

                {{-- Acao, nao configuracao: pede a troca de senha a toda a equipe (spec troca de senha, 8.5).
                     O JS abre a janela com Agora/Amanha e o codigo do app; `data-total` diz quantas pessoas. --}}
                @php
                    $progresso = $progressoDaTroca;
                    $faltaTexto = null;
                    if ($progresso !== null && $progresso['faltam'] !== []) {
                        $nomes = $progresso['faltam'];
                        if ($progresso['mais'] > 0) {
                            $faltaTexto = implode(', ', $nomes).' e mais '.$progresso['mais'].' '.($progresso['mais'] === 1 ? 'pessoa' : 'pessoas');
                        } else {
                            $ultimo = array_pop($nomes);
                            $faltaTexto = $nomes === [] ? $ultimo : implode(', ', $nomes).' e '.$ultimo;
                        }
                    }
                    $percentual = $progresso !== null && $progresso['total'] > 0 ? (int) round(100 * $progresso['trocaram'] / $progresso['total']) : 0;
                @endphp
                <div class="card mb-0 mt-4 seg-emergencia">
                    <div class="card-body d-flex flex-wrap align-items-start gap-3">
                        <span class="seg-icone seg-icone-alerta" aria-hidden="true"><i class="feather-alert-triangle"></i></span>
                        <div class="seg-meio">
                            <h6 class="fw-semibold mb-1">Pedir troca de senha a toda a equipe</h6>
                            <p class="fs-12 text-muted mb-0">
                                Para quando você desconfia que uma senha vazou, alguém saiu da empresa levando acessos ou um
                                computador foi roubado. Todos, inclusive você, criam uma senha nova.
                            </p>
                            @if($progresso !== null)
                                <div class="seg-pedido mt-3" role="status">
                                    @if($progresso['vale_a_partir']->isFuture())
                                        <strong>Troca agendada para {{ $progresso['vale_a_partir']->setTimezone($fuso)->format('d/m') }}, a partir da meia-noite.</strong>
                                    @else
                                        <strong>Troca pedida em {{ $progresso['pedida_em']->setTimezone($fuso)->format('d/m') }} às {{ $progresso['pedida_em']->setTimezone($fuso)->format('H:i') }}.</strong>
                                    @endif
                                    {{ $progresso['trocaram'] }} de {{ $progresso['total'] }} {{ $progresso['total'] === 1 ? 'pessoa já trocou a senha.' : 'pessoas já trocaram a senha.' }}
                                    <div class="progress seg-pedido-barra" role="progressbar" aria-label="Pessoas que já trocaram a senha"
                                         aria-valuenow="{{ $progresso['trocaram'] }}" aria-valuemin="0" aria-valuemax="{{ $progresso['total'] }}">
                                        <div class="progress-bar bg-success" style="width: {{ $percentual }}%"></div>
                                    </div>
                                    @if($faltaTexto !== null)
                                        {{ count($progresso['faltam']) === 1 && $progresso['mais'] === 0 ? 'Ainda falta:' : 'Ainda faltam:' }} {{ $faltaTexto }}.
                                    @else
                                        Todos já trocaram a senha.
                                    @endif
                                </div>
                            @endif
                        </div>
                        <button type="button" class="btn btn-outline-danger" data-pedir-troca-senha
                                data-url="{{ route('seguranca.configuracoes.troca-senha') }}" data-total="{{ $totalDaEquipe }}"
                                @unless($podeAlterar) disabled aria-describedby="seg-so-leitura" title="Ative a verificação em duas etapas na sua conta para pedir" @endunless>
                            <i class="feather-refresh-cw me-2" aria-hidden="true"></i>{{ $progresso !== null ? 'Pedir de novo' : 'Pedir troca de senha' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <p class="fs-12 text-muted mt-3 mb-0">
            <i class="feather-clock me-1" aria-hidden="true"></i>Toda mudança fica registrada na Auditoria: quem mudou, o quê e quando.
        </p>
    </div>
@endsection
