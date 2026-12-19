{{-- Exportar (so quem pode: @can no cabecalho). Planilha de um periodo (CSV/XLSX) e PDF do dia,
     sempre com os filtros da tela. `data-sem-loading`: o download nao troca de pagina, e o
     spinner do mn-admin.js ficaria preso no botao. `data-bs-auto-close="outside"`: o menu nao
     fecha enquanto as datas sao escolhidas. --}}
<div class="dropdown">
    <button type="button" class="btn btn-sm btn-primary dropdown-toggle" data-bs-toggle="dropdown"
            data-bs-auto-close="outside" aria-expanded="false" aria-label="Exportar">
        <i class="feather-download"></i><span class="d-none d-sm-inline ms-1">Exportar</span>
    </button>
    <div class="dropdown-menu dropdown-menu-end p-3 aud-exportar">
        <div class="aud-detalhe-titulo">Planilha de um período</div>
        <form method="GET" action="{{ route('auditoria.exportar') }}" data-sem-loading>
            @foreach($filtros->parametros() as $nome => $valor)
                <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
            @endforeach
            <div class="row g-2 mb-2">
                <div class="col-6">
                    <label class="form-label fs-11 mb-1" for="exportar-de">De</label>
                    <input type="date" id="exportar-de" name="de" class="form-control form-control-sm"
                           value="{{ $dia }}" max="{{ $hoje }}" required>
                </div>
                <div class="col-6">
                    <label class="form-label fs-11 mb-1" for="exportar-ate">Até</label>
                    <input type="date" id="exportar-ate" name="ate" class="form-control form-control-sm"
                           value="{{ $dia }}" max="{{ $hoje }}" required>
                </div>
            </div>
            <p class="fs-11 text-muted mb-2">
                Até {{ config('auditoria.exportacao_max_dias') }} dias por arquivo, com os filtros desta tela.
            </p>
            <div class="row g-2">
                <div class="col-6">
                    <button type="submit" name="formato" value="csv" class="btn btn-sm btn-light w-100">
                        <i class="feather-file-text me-1"></i>CSV
                    </button>
                </div>
                <div class="col-6">
                    <button type="submit" name="formato" value="xlsx" class="btn btn-sm btn-light w-100">
                        <i class="feather-grid me-1"></i>Excel
                    </button>
                </div>
            </div>
        </form>

        <div class="dropdown-divider my-3"></div>

        <div class="aud-detalhe-titulo">Relatório do dia</div>
        <a href="{{ route('auditoria.pdf', $parametrosDaTela()) }}" class="btn btn-sm btn-outline-primary w-100">
            <i class="feather-printer me-1"></i>PDF do dia
        </a>
        <p class="fs-11 text-muted mt-2 mb-0">
            As {{ config('auditoria.pdf_max_linhas') }} atividades mais recentes; para o dia inteiro, use a planilha.
        </p>
    </div>
</div>
