{{-- A linha do tempo do periodo, mais recentes primeiro, uma linha por operacao (as demais linhas
     do mesmo lote viram sub-itens), agrupada por hora (um dia) ou por dia (periodo). O cabecalho
     conta com TODOS os filtros e mostra cada filtro ativo como uma etiqueta que tira so ele.

     Pagina pelo cursor: "Carregar mais" e um link GET para a pagina seguinte; o JS da tela busca
     o mesmo endereco como JSON e emenda os itens na lista (`data-lista-auditoria`). O aviso de
     fim (`data-fim-lista`) nasce escondido enquanto ha mais para carregar. --}}
@php
    $acoesTexto = fn (int $n): string => $n.' '.($n === 1 ? 'ação' : 'ações');
    $registrosTexto = fn (int $n): string => $n.' '.($n === 1 ? 'registro' : 'registros');
    $fuso = config('auditoria.fuso') === 'America/Sao_Paulo' ? 'horário de Brasília' : 'fuso '.config('auditoria.fuso');
    $textoTotais = $acoesTexto($totais['operacoes']).' · '.$registrosTexto($totais['atividades']).' · mais recentes primeiro · '.$fuso;

    // Etiquetas dos filtros ativos, na ordem do formulario: [parametro, rotulo].
    $nomeDaPessoa = $filtros->pessoa !== null ? ($pessoas->firstWhere('id', $filtros->pessoa)?->nome ?? 'Pessoa #'.$filtros->pessoa) : null;
    $nomeDaUnidade = $filtros->unidade !== null ? ($unidades->firstWhere('id', $filtros->unidade)?->nome ?? 'Unidade #'.$filtros->unidade) : null;
    $etiquetas = array_filter([
        'pessoa' => $nomeDaPessoa,
        'unidade' => $nomeDaUnidade,
        'categoria' => $filtros->categoria?->label(),
        'modulo' => $filtros->modulo?->label(),
        'ponto' => $filtros->ponto?->label(),
        'atencao' => $filtros->soAtencao ? 'Só pontos de atenção' : null,
    ], fn (?string $rotulo): bool => $rotulo !== null);

    $inicio = \Carbon\CarbonImmutable::parse($periodo->de)->locale('pt_BR');
    $quando = $periodo->umDia()
        ? 'em '.$inicio->isoFormat('D [de] MMMM')
        : 'entre '.$inicio->format('d/m').' e '.\Carbon\CarbonImmutable::parse($periodo->ate)->format('d/m/Y');

    $temMais = $atividades->nextCursor() !== null;
    $temAnterior = $atividades->previousCursor() !== null;
@endphp
<section class="card mb-0 aud-tempo" aria-labelledby="aud-tempo-titulo">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0" id="aud-tempo-titulo"><i class="feather-clock me-2 text-muted"></i>Linha do tempo</h5>
            <span class="fs-12 text-muted" data-totais>{{ $textoTotais }}</span>
        </div>
        @if($etiquetas !== [])
            <div class="aud-etiquetas">
                @foreach($etiquetas as $parametro => $rotulo)
                    <a href="{{ $urlTela([$parametro => null]) }}" class="aud-etiqueta" data-tirar-filtro="{{ $parametro }}" aria-label="Remover filtro {{ $rotulo }}">
                        {{ $rotulo }}<i class="feather-x" aria-hidden="true"></i>
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    <div class="aud-rolagem">
        @if($linhas->isEmpty())
            <div class="text-center py-5 px-3">
                <div class="aud-vazio-icone mx-auto mb-3">
                    <i class="{{ $filtros->algum() ? 'feather-filter' : 'feather-coffee' }}"></i>
                </div>
                @if($filtros->algum())
                    <h6 class="fw-semibold mb-1">Nenhuma ação com esses filtros</h6>
                    <p class="text-muted fs-13 mb-3">{{ ucfirst($noPeriodo) }}, nada do que aconteceu combina com o recorte escolhido.</p>
                    <a href="{{ $urlTela(['pessoa' => null, 'unidade' => null, 'categoria' => null, 'modulo' => null, 'ponto' => null, 'atencao' => null]) }}"
                       class="btn btn-sm btn-light d-inline-flex" data-limpar-vazio>
                        <i class="feather-x me-1"></i>Limpar filtros
                    </a>
                @else
                    <h6 class="fw-semibold mb-1">Nenhuma movimentação {{ $noPeriodo }}</h6>
                    <p class="text-muted fs-13 mb-3 mx-auto" style="max-width: 480px;">
                        @if($periodo->ate === $periodo->hoje)
                            Assim que você ou alguém da equipe entrar no sistema ou cadastrar, alterar ou excluir
                            algo, aparece aqui — com quem fez, a hora e o que mudou.
                        @else
                            Ninguém entrou no sistema nem alterou nada {{ $quando }}.
                        @endif
                    </p>
                    <a href="{{ $urlTela($periodo->anterior()->parametros()) }}" class="btn btn-sm btn-light d-inline-flex">
                        <i class="feather-chevron-left me-1"></i>{{ $periodo->umDia() ? 'Ver o dia anterior' : 'Ver o período anterior' }}
                    </a>
                @endif
            </div>
        @else
            <ol class="aud-timeline" data-lista-auditoria>
                @include('auditoria::_itens')
            </ol>

            <div class="aud-rodape-lista" data-rodape-lista>
                @if($temAnterior)
                    <a href="{{ $urlTela() }}" class="btn btn-sm btn-light" data-voltar-ao-inicio>
                        <i class="feather-chevrons-up me-1"></i>Voltar ao início
                    </a>
                @endif
                @if($temMais)
                    <a href="{{ $atividades->nextPageUrl() }}" class="btn btn-sm btn-primary" data-carregar-mais>
                        Carregar mais<i class="feather-chevron-down ms-1"></i>
                    </a>
                @endif
                <p data-fim-lista @if($temMais) hidden @endif>
                    Fim {{ $periodo->umDia() ? 'do dia' : 'do período' }} · {{ $acoesTexto($totais['operacoes']) }}
                </p>
            </div>
        @endif
    </div>
</section>
