{{-- Recorte do dia (GET). O dia vai num campo oculto e o "Limpar" volta ao mesmo dia sem filtros.
     Pessoas e unidades sao so as da rede (inclusive quem saiu: o passado dela segue na trilha).
     Filtro invalido volta para esta tela com o erro (FiltrarAuditoriaRequest::getRedirectUrl). --}}
@php
    $mostrarUnidade = $variasUnidades || $filtros->unidade !== null || $errors->has('unidade');
    $coluna = $mostrarUnidade ? 'col-12 col-sm-6 col-lg-3' : 'col-12 col-sm-6 col-lg-4';
@endphp
<x-filtros-listagem :action="route('auditoria.index', ['dia' => $dia])" :ativo="$filtros->algum() || $errors->any()">
    <input type="hidden" name="dia" value="{{ $dia }}">

    <div class="{{ $coluna }}">
        <label class="form-label" for="filtro-pessoa">Pessoa</label>
        <select id="filtro-pessoa" name="pessoa" class="form-select @error('pessoa') is-invalid @enderror">
            <option value="">Todas as pessoas</option>
            @foreach($pessoas as $pessoa)
                <option value="{{ $pessoa->id }}" @selected($filtros->pessoa === $pessoa->id)>
                    {{ $pessoa->nome }}{{ $pessoa->deleted_at ? ' (saiu da equipe)' : '' }}
                </option>
            @endforeach
        </select>
        @error('pessoa') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>

    @if($mostrarUnidade)
        <div class="{{ $coluna }}">
            <label class="form-label" for="filtro-unidade">Unidade</label>
            <select id="filtro-unidade" name="unidade" class="form-select @error('unidade') is-invalid @enderror">
                <option value="">Todas as unidades</option>
                @foreach($unidades as $unidade)
                    <option value="{{ $unidade->id }}" @selected($filtros->unidade === $unidade->id)>
                        {{ $unidade->nome }}{{ $unidade->deleted_at ? ' (encerrada)' : '' }}
                    </option>
                @endforeach
            </select>
            @error('unidade') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    @endif

    <div class="{{ $coluna }}">
        <label class="form-label" for="filtro-categoria">
            Categoria
            <x-label-info content="<b>Alterações</b>: o que foi criado, alterado ou excluído.<br><b>Acessos</b>: entradas, saídas, tentativas e verificação em duas etapas.<br><b>Exportações</b>: arquivos gerados e baixados." />
        </label>
        <select id="filtro-categoria" name="categoria" class="form-select @error('categoria') is-invalid @enderror">
            <option value="">Todas</option>
            @foreach(\App\Modules\Auditoria\Enums\CategoriaAuditoria::cases() as $categoria)
                <option value="{{ $categoria->value }}" @selected($filtros->categoria === $categoria)>{{ $categoria->label() }}</option>
            @endforeach
        </select>
        @error('categoria') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>

    <div class="{{ $coluna }}">
        <label class="form-label" for="filtro-modulo">Módulo</label>
        <select id="filtro-modulo" name="modulo" class="form-select @error('modulo') is-invalid @enderror">
            <option value="">Todos</option>
            @foreach(\App\Modules\Auditoria\Enums\ModuloAuditoria::cases() as $modulo)
                <option value="{{ $modulo->value }}" @selected($filtros->modulo === $modulo)>{{ $modulo->label() }}</option>
            @endforeach
        </select>
        @error('modulo') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</x-filtros-listagem>
