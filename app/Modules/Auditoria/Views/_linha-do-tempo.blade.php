{{-- A linha do tempo do dia, mais recentes primeiro, uma linha por operacao (as demais linhas do
     mesmo lote viram sub-itens). Pagina pelo cursor: "Carregar mais" e um link GET.

     Operacao partida entre paginas: a paginacao segue por linha de proposito (lotes de
     requisicoes simultaneas se intercalam no tempo; esticar a pagina ate o fim de um lote faria
     o cursor pular linhas de outra operacao). Quando a fronteira cai no meio de um lote, a
     linha avisa nas duas paginas — `$partidas`, de AuditoriaService::operacoesPartidas. --}}
<div class="card stretch stretch-full">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0"><i class="feather-clock me-2 text-muted"></i>Linha do tempo</h5>
            <span class="fs-12 text-muted">Mais recentes primeiro · {{ config('auditoria.fuso') === 'America/Sao_Paulo' ? 'horário de Brasília' : 'fuso '.config('auditoria.fuso') }}</span>
        </div>
        @if($linhas->isNotEmpty())
            <span class="fs-12 text-muted d-none d-md-inline"><i class="feather-chevron-right me-1"></i>Clique numa ação para ver o que mudou e de onde veio</span>
        @endif
    </div>

    <div class="card-body p-0">
        @if($linhas->isEmpty())
            <div class="text-center py-5 px-3">
                <div class="aud-vazio-icone mx-auto mb-3">
                    <i class="{{ $filtros->algum() ? 'feather-filter' : 'feather-coffee' }}"></i>
                </div>
                @if($filtros->algum())
                    <h6 class="fw-semibold mb-1">Nenhuma ação com esses filtros</h6>
                    <p class="text-muted fs-13 mb-3">Neste dia, nada do que aconteceu combina com o recorte escolhido.</p>
                    <a href="{{ route('auditoria.index', ['dia' => $dia]) }}" class="btn btn-sm btn-light d-inline-flex">
                        <i class="feather-x me-1"></i>Limpar filtros
                    </a>
                @else
                    <h6 class="fw-semibold mb-1">Nenhuma movimentação neste dia</h6>
                    <p class="text-muted fs-13 mb-3 mx-auto" style="max-width: 480px;">
                        @if($ehHoje)
                            Assim que você ou alguém da equipe entrar no sistema ou cadastrar, alterar ou excluir
                            algo, aparece aqui — com quem fez, a hora e o que mudou.
                        @else
                            Ninguém entrou no sistema nem alterou nada em {{ $data->isoFormat('D [de] MMMM') }}.
                        @endif
                    </p>
                    <a href="{{ $urlTela(['dia' => $diaAnterior]) }}" class="btn btn-sm btn-light d-inline-flex">
                        <i class="feather-chevron-left me-1"></i>Ver o dia anterior
                    </a>
                @endif
            </div>
        @else
            <ol class="aud-timeline">
                @foreach($linhas as $linha)
                    @include('auditoria::_linha', ['linha' => $linha])
                @endforeach
            </ol>
        @endif
    </div>

    @if($atividades->previousCursor() !== null || $atividades->nextCursor() !== null)
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                @if($atividades->previousCursor() !== null)
                    <a href="{{ $urlTela() }}" class="btn btn-sm btn-light">
                        <i class="feather-chevrons-up me-1"></i>Voltar ao início do dia
                    </a>
                @endif
            </div>
            @if($atividades->nextCursor() !== null)
                <a href="{{ $atividades->nextPageUrl() }}" class="btn btn-sm btn-primary">
                    Carregar mais<i class="feather-chevron-down ms-1"></i>
                </a>
            @endif
        </div>
    @endif
</div>
