{{-- A barra da tela, numa linha so na tela larga: periodo (setas + seletor), filtros (com o "Limpar"),
     o botao "Resumo" (so abaixo de 992px, abre a coluna como gaveta) e Exportar. Todos os links
     levam o periodo e os filtros; o proximo periodo nao existe enquanto hoje nao acabou.
     Erro do periodo (de/ate/dia) aparece aqui; erro de um filtro marca o select. --}}
@php
    $anterior = $periodo->anterior();
    $proximo = $periodo->proximo();
    $mostrarUnidade = $variasUnidades || $filtros->unidade !== null || $errors->has('unidade');
    $errosDoPeriodo = collect(['de', 'ate', 'dia', 'ponto', 'atencao', 'cursor'])
        ->flatMap(fn (string $campo): array => $errors->get($campo))
        ->unique();
@endphp
<div class="card mb-3 aud-barra">
    <div class="card-body">
        <div class="aud-periodo">
            <a data-periodo="anterior" href="{{ $urlTela($anterior->parametros()) }}" class="btn btn-light aud-seta"
               aria-label="Período anterior" title="Anterior: {{ $anterior->datas() }}">
                <i class="feather-chevron-left"></i>
            </a>

            @include('auditoria::_periodo')

            @if($proximo)
                <a data-periodo="proximo" href="{{ $urlTela($proximo->parametros()) }}" class="btn btn-light aud-seta"
                   aria-label="Próximo período" title="Próximo: {{ $proximo->datas() }}">
                    <i class="feather-chevron-right"></i>
                </a>
            @else
                <button data-periodo="proximo" type="button" class="btn btn-light aud-seta" disabled
                        aria-label="Próximo período" title="Hoje ainda está em andamento">
                    <i class="feather-chevron-right"></i>
                </button>
            @endif
        </div>

        {{-- Os selects enviam o form ao mudar; o periodo e os filtros da coluna (ponto, so os de
             atencao) vao em campos ocultos. Pessoas e unidades sao so as da rede (inclusive
             quem saiu: o passado dela segue na trilha). --}}
        <form method="GET" action="{{ route('auditoria.index') }}" class="aud-filtros" data-filtros data-sem-loading>
            <input type="hidden" name="de" value="{{ $periodo->de }}">
            <input type="hidden" name="ate" value="{{ $periodo->ate }}">
            @if($filtros->ponto)
                <input type="hidden" name="ponto" value="{{ $filtros->ponto->value }}">
            @endif
            @if($filtros->soAtencao)
                <input type="hidden" name="atencao" value="1">
            @endif

            <select id="filtro-pessoa" name="pessoa" class="form-select @error('pessoa') is-invalid @enderror" aria-label="Pessoa" data-submeter-ao-mudar>
                <option value="">Todas as pessoas</option>
                @foreach($pessoas as $pessoa)
                    <option value="{{ $pessoa->id }}" @selected($filtros->pessoa === $pessoa->id)>
                        {{ $pessoa->nome }}{{ $pessoa->deleted_at ? ' (saiu da equipe)' : '' }}
                    </option>
                @endforeach
            </select>

            @if($mostrarUnidade)
                <select id="filtro-unidade" name="unidade" class="form-select @error('unidade') is-invalid @enderror" aria-label="Unidade" data-submeter-ao-mudar>
                    <option value="">Todas as unidades</option>
                    @foreach($unidades as $unidade)
                        <option value="{{ $unidade->id }}" @selected($filtros->unidade === $unidade->id)>
                            {{ $unidade->nome }}{{ $unidade->deleted_at ? ' (encerrada)' : '' }}
                        </option>
                    @endforeach
                </select>
            @endif

            <select id="filtro-categoria" name="categoria" class="form-select @error('categoria') is-invalid @enderror" aria-label="Categoria"
                    title="Alterações: o que foi criado, alterado ou excluído. Acessos: entradas, saídas, tentativas e verificação em duas etapas. Exportações: arquivos gerados e baixados."
                    data-submeter-ao-mudar>
                <option value="">Todas as categorias</option>
                @foreach(\App\Modules\Auditoria\Enums\CategoriaAuditoria::cases() as $categoria)
                    <option value="{{ $categoria->value }}" @selected($filtros->categoria === $categoria)>{{ $categoria->label() }}</option>
                @endforeach
            </select>

            <select id="filtro-modulo" name="modulo" class="form-select @error('modulo') is-invalid @enderror" aria-label="Módulo" data-submeter-ao-mudar>
                <option value="">Todos os módulos</option>
                @foreach(\App\Modules\Auditoria\Enums\ModuloAuditoria::cases() as $modulo)
                    <option value="{{ $modulo->value }}" @selected($filtros->modulo === $modulo)>{{ $modulo->label() }}</option>
                @endforeach
            </select>

            {{-- Tira todos os filtros (inclusive ponto e "so eles"), mantendo o periodo. --}}
            @if($filtros->algum())
                <a href="{{ $urlTela(['pessoa' => null, 'unidade' => null, 'categoria' => null, 'modulo' => null, 'ponto' => null, 'atencao' => null]) }}"
                   class="btn btn-light aud-limpar" data-limpar-filtros>
                    <i class="feather-x me-1"></i>Limpar
                </a>
            @endif
        </form>

        <div class="aud-acoes">
            <button type="button" class="btn btn-light d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#aud-resumo" aria-controls="aud-resumo">
                <i class="feather-sidebar me-1"></i>Resumo
                @if($resumo->totalPontos > 0)
                    <span class="badge bg-danger rounded-pill ms-1" data-resumo-pontos>{{ $resumo->totalPontos }}</span>
                @endif
            </button>

            @can('exportar', \App\Modules\Auditoria\Models\Atividade::class)
                @include('auditoria::_exportar')
            @endcan
        </div>
    </div>

    @if($errosDoPeriodo->isNotEmpty())
        <div class="alert alert-danger d-flex align-items-start gap-2 mx-3 mb-3 mt-0 py-2 fs-13" role="alert" data-erro-periodo>
            <i class="feather-alert-circle mt-1"></i>
            <div>
                @foreach($errosDoPeriodo as $mensagem)
                    <div>{{ $mensagem }}</div>
                @endforeach
            </div>
        </div>
    @endif
</div>
