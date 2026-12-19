{{-- Coluna Resumo: o ESCOPO do periodo (periodo + unidade) — pessoa, categoria, modulo e ponto
     nao reduzem a coluna, senao filtrar uma pessoa sumiria com as outras.

     Pontos de atencao: uma linha por tipo que aconteceu, com o icone, o nome e quantas acoes;
     vermelho para os graves, ambar para conferir. Cada linha liga/desliga o filtro `ponto`; "so
     eles" liga/desliga `atencao` (escolher um desliga o outro). O total do selo e o numero real
     de acoes — NUNCA a soma dos tipos: um estorno tambem e cancelamento e contaria duas vezes.

     Pessoas: quem agiu logado, de quem fez mais para quem fez menos, com busca (o JS da tela
     filtra a lista) e rolagem propria. Cada linha liga/desliga o filtro `pessoa`. A pessoa
     filtrada que nao agiu logado no escopo (so tentativas de entrar na conta dela, por exemplo)
     ganha uma linha marcada com 0 acoes logo abaixo de "Todas" — o nome vem das pessoas da rede.

     Abaixo de 992px a coluna vira gaveta (offcanvas), aberta pelo botao "Resumo" da barra. --}}
@php
    $tiposComPontos = collect(\App\Modules\Auditoria\Enums\TipoPontoDeAtencao::cases())
        ->filter(fn ($tipo) => ($resumo->pontosPorTipo[$tipo->value] ?? 0) > 0);
    $gruposDePontos = ['danger' => 'Graves', 'warning' => 'Para conferir'];
    $maisAcoes = max(1, (int) $resumo->porPessoa->max('operacoes'));
    $acoes = fn (int $n): string => $n.' '.($n === 1 ? 'ação' : 'ações');
    $filtradaSemAcao = $filtros->pessoa !== null && ! $resumo->porPessoa->contains('id', $filtros->pessoa)
        ? $pessoas->firstWhere('id', $filtros->pessoa)
        : null;
@endphp
<aside id="aud-resumo" class="offcanvas-lg offcanvas-start aud-lateral" tabindex="-1" aria-labelledby="aud-resumo-titulo">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title" id="aud-resumo-titulo">Resumo {{ $periodo->umDia() ? 'do dia' : 'do período' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#aud-resumo" aria-label="Fechar"></button>
    </div>

    <div class="offcanvas-body d-flex flex-column">
        <section class="card mb-0 aud-cartao" aria-labelledby="aud-titulo-atencao">
            <div class="aud-cartao-cab">
                <span class="d-flex align-items-center gap-2">
                    <h2 id="aud-titulo-atencao">Pontos de atenção</h2>
                    @if($resumo->totalPontos > 0)
                        <span class="badge bg-danger rounded-pill" data-total-pontos>{{ $resumo->totalPontos }}</span>
                    @endif
                </span>
                @if($resumo->totalPontos > 0)
                    <a href="{{ $urlTela($filtros->soAtencao ? ['atencao' => null] : ['atencao' => 1, 'ponto' => null]) }}"
                       class="aud-chip-mini" data-so-atencao title="Mostrar na linha do tempo só as ações com ponto de atenção"
                       @if($filtros->soAtencao) aria-current="true" @endif>
                        @if($filtros->soAtencao)<i class="feather-check"></i>@endif só eles
                    </a>
                @endif
            </div>

            @if($resumo->totalPontos === 0)
                <div class="aud-sem-atencao bg-soft-success text-success">
                    <i class="feather-check-circle"></i>Nenhum ponto de atenção {{ $noPeriodo }}.
                </div>
            @else
                <div class="aud-tiles">
                    @foreach($gruposDePontos as $cor => $titulo)
                        @php $doGrupo = $tiposComPontos->filter(fn ($tipo) => $tipo->cor() === $cor); @endphp
                        @if($doGrupo->isNotEmpty())
                            <div class="aud-grupo-lat">{{ $titulo }}</div>
                            @foreach($doGrupo as $tipo)
                                @php $ativo = $filtros->ponto === $tipo; @endphp
                                <a data-ponto="{{ $tipo->value }}" href="{{ $urlTela($ativo ? ['ponto' => null] : ['ponto' => $tipo->value, 'atencao' => null]) }}"
                                   class="aud-tile aud-tile-{{ $cor }}" title="{{ $ativo ? 'Ver todas as ações' : 'Ver só: '.$tipo->label() }}"
                                   @if($ativo) aria-current="true" @endif>
                                    <span class="aud-tile-ic bg-soft-{{ $cor }} text-{{ $cor }}"><i class="{{ $tipo->icone() }}"></i></span>
                                    <span class="aud-tile-r">{{ $tipo->label() }}</span>
                                    <span class="aud-tile-n">{{ $resumo->pontosPorTipo[$tipo->value] }}</span>
                                </a>
                            @endforeach
                        @endif
                    @endforeach
                </div>
            @endif
        </section>

        <section class="card mb-0 aud-cartao aud-cartao-pessoas" aria-labelledby="aud-titulo-pessoas">
            <div class="aud-cartao-cab">
                <h2 id="aud-titulo-pessoas">{{ $periodo->umDia() ? 'Pessoas do dia' : 'Pessoas no período' }}</h2>
                <span class="badge rounded-pill aud-neutro" data-total-pessoas>{{ $resumo->porPessoa->count() }}</span>
            </div>

            @if($resumo->porPessoa->isNotEmpty())
                <div class="aud-busca">
                    <i class="feather-search" aria-hidden="true"></i>
                    <input type="search" class="form-control" placeholder="Buscar pessoa…" aria-label="Buscar pessoa"
                           autocomplete="off" data-busca-pessoa>
                </div>
            @endif

            <div class="aud-lista-pessoas" data-lista-pessoas>
                <a href="{{ $urlTela(['pessoa' => null]) }}" class="aud-lin" data-pessoa-todas @if($filtros->pessoa === null) aria-current="true" @endif>
                    <span class="aud-avatar aud-avatar-sm aud-neutro" aria-hidden="true"><i class="feather-users"></i></span>
                    <span class="aud-lin-info">
                        <span class="aud-lin-nome">Todas as pessoas</span>
                        <span class="aud-lin-sub">{{ $acoes($totaisDoEscopo['operacoes']) }}</span>
                    </span>
                </a>

                @if($filtradaSemAcao)
                    <a href="{{ $urlTela(['pessoa' => null]) }}" class="aud-lin" data-pessoa-nome="{{ $filtradaSemAcao->nome }}"
                       title="Nenhuma ação logada {{ $noPeriodo }}" aria-current="true">
                        @include('auditoria::_avatar', ['pessoaId' => $filtradaSemAcao->id, 'nome' => $filtradaSemAcao->nome, 'tamanho' => 'sm'])
                        <span class="aud-lin-info">
                            <span class="aud-lin-nome">{{ $filtradaSemAcao->nome }}</span>
                            <span class="aud-lin-sub">{{ $acoes(0) }}</span>
                        </span>
                    </a>
                @endif

                @foreach($resumo->porPessoa as $quem)
                    @php $ativa = $filtros->pessoa === $quem['id']; @endphp
                    <a href="{{ $urlTela(['pessoa' => $ativa ? null : $quem['id']]) }}" class="aud-lin" data-pessoa-nome="{{ $quem['nome'] }}"
                       title="{{ $quem['atividades'] }} {{ $quem['atividades'] === 1 ? 'registro' : 'registros' }}"
                       @if($ativa) aria-current="true" @endif>
                        @include('auditoria::_avatar', ['pessoaId' => $quem['id'], 'nome' => $quem['nome'], 'tamanho' => 'sm'])
                        <span class="aud-lin-info">
                            <span class="aud-lin-nome">{{ $quem['nome'] }}</span>
                            <span class="aud-lin-sub">{{ $acoes($quem['operacoes']) }}@if($quem['atencao'] > 0) · <b class="text-danger fw-semibold">{{ $quem['atencao'] }} de atenção</b>@endif</span>
                        </span>
                        <span class="aud-barrinha" aria-hidden="true"><span style="width: {{ (int) round($quem['operacoes'] / $maisAcoes * 100) }}%"></span></span>
                    </a>
                @endforeach

                @if($resumo->porPessoa->isEmpty())
                    <p class="aud-vazio-lat">Ninguém da equipe agiu logado {{ $noPeriodo }} — só tentativas de entrada ou tarefas automáticas do sistema.</p>
                @endif
                <p class="aud-vazio-lat" data-busca-vazia hidden>Ninguém com esse nome {{ $noPeriodo }}.</p>
            </div>
        </section>
    </div>
</aside>
