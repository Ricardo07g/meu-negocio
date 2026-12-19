{{-- Que dia e este: navegacao dia a dia (o dia e o de Sao Paulo), seletor de data e exportacao.
     Todos os links levam os filtros junto; o proximo dia nao existe enquanto hoje nao acabou. --}}
<div class="card stretch stretch-full mb-4 aud-cabecalho">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="d-flex align-items-center gap-2 gap-sm-3 aud-cabecalho-dia">
                <a href="{{ $urlTela(['dia' => $diaAnterior]) }}" class="btn btn-light aud-nav-dia" data-dia="anterior"
                   title="{{ ucfirst($data->subDay()->isoFormat('dddd, D [de] MMMM')) }}" aria-label="Dia anterior">
                    <i class="feather-chevron-left"></i><span class="d-none d-md-inline ms-1">Dia anterior</span>
                </a>

                <div class="aud-dia text-center flex-grow-1">
                    <div class="aud-dia-semana">{{ $ehHoje ? 'Hoje · ' : '' }}{{ $data->isoFormat('dddd') }}</div>
                    <div class="aud-dia-data">
                        <span class="d-none d-sm-inline">{{ $data->isoFormat('D [de] MMMM [de] YYYY') }}</span>
                        <span class="d-sm-none">{{ $data->format('d/m/Y') }}</span>
                    </div>
                </div>

                @if($proximoDia)
                    <a href="{{ $urlTela(['dia' => $proximoDia]) }}" class="btn btn-light aud-nav-dia" data-dia="proximo"
                       title="{{ ucfirst($data->addDay()->isoFormat('dddd, D [de] MMMM')) }}" aria-label="Próximo dia">
                        <span class="d-none d-md-inline me-1">Próximo dia</span><i class="feather-chevron-right"></i>
                    </a>
                @else
                    <button type="button" class="btn btn-light aud-nav-dia" data-dia="proximo" disabled
                            title="Hoje ainda está em andamento" aria-label="Próximo dia">
                        <span class="d-none d-md-inline me-1">Próximo dia</span><i class="feather-chevron-right"></i>
                    </button>
                @endif
            </div>

            <div class="d-flex align-items-center gap-2 aud-cabecalho-acoes">
                {{-- Ir direto a um dia: os filtros vao junto em campos ocultos. --}}
                <form method="GET" action="{{ route('auditoria.index') }}" class="m-0" data-sem-loading data-ir-para-o-dia>
                    @foreach($filtros->parametros() as $nome => $valor)
                        <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
                    @endforeach
                    <input type="date" name="dia" class="form-control aud-data-input" aria-label="Ir para o dia"
                           value="{{ $dia }}" max="{{ $hoje }}" data-submeter-ao-mudar>
                </form>

                @unless($ehHoje)
                    <a href="{{ $urlTela(['dia' => $hoje]) }}" class="btn btn-sm btn-outline-primary">Hoje</a>
                @endunless

                @can('exportar', \App\Modules\Auditoria\Models\Atividade::class)
                    @include('auditoria::_exportar')
                @endcan
            </div>
        </div>
    </div>
</div>
