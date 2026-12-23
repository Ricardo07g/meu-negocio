@extends('layouts.app')

@php $cobrando = isset($agendamento) && $agendamento; @endphp

@section('titulo', ($cobrando ? 'Cobrar Atendimento' : 'Nova Venda').' - Meu Negócio')
@section('titulo-pagina', $cobrando ? 'Cobrar Atendimento' : 'Nova Venda')
@section('breadcrumb')
    @if($cobrando)
        <li class="breadcrumb-item"><a href="{{ route('agenda.index') }}">Agenda</a></li>
        <li class="breadcrumb-item active">Cobrar</li>
    @else
        <li class="breadcrumb-item"><a href="{{ route('vendas.index') }}">Vendas</a></li>
        <li class="breadcrumb-item active">Novo</li>
    @endif
@endsection

@section('content')
    @if($unidadeDoOutroPedido)
        <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4" role="status">
            <div>
                <div class="fw-semibold">Você tem um pedido de desconto em andamento</div>
                <div class="fs-13">É de outra venda. Se você pedir uma nova aprovação aqui, a anterior é cancelada.</div>
            </div>
            <a href="{{ route('vendas.create', ['empresa_id' => $unidadeDoOutroPedido]) }}" class="btn btn-warning"><i class="feather-arrow-right me-2"></i>Abrir o pedido</a>
        </div>
    @endif

    {{-- novalidate: a validacao do cliente e feita 100% via JS (coletarPendencias),
         evitando bloqueios nativos silenciosos (ex.: stepMismatch em valores). --}}
    <form action="{{ route('vendas.store') }}" method="POST" id="formNovaVenda" class="mn-venda-form" novalidate @if($cobrando) data-cobranca @endif>
        @csrf
        <input type="hidden" name="tipo_venda" id="tipoVendaInput" value="{{ old('tipo_venda', 'servico') }}">

        <div class="row g-4">
        {{-- Com um pedido de desconto em aberto, esta coluna fica `inert`: so leitura, mas os campos
             continuam no envio (desabilitar os tiraria do formulario). --}}
        <div class="col-12 col-xl-8 col-xxl-9" id="vendaCampos">

        @if($cobrando)
            {{-- Cobranca de atendimento: o que foi feito ja esta decidido na agenda.
                 Esta tela so responde "como o cliente vai pagar". --}}
            <input type="hidden" name="agendamento_id" value="{{ $agendamento->id }}">

            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0">Atendimento realizado</h5>
                    <a href="{{ route('agenda.index') }}" class="btn btn-sm btn-light">
                        <i class="feather-calendar me-1"></i>Voltar à agenda
                    </a>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-6 col-md-3">
                            <div class="fs-11 text-uppercase text-muted mb-1">Cliente</div>
                            <div class="fw-semibold">{{ $agendamento->cliente->nome ?? '—' }}</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="fs-11 text-uppercase text-muted mb-1">Serviço</div>
                            <div class="fw-semibold">{{ $agendamento->servico->nome ?? '—' }}</div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="fs-11 text-uppercase text-muted mb-1">Atendente</div>
                            <div class="fw-semibold">{{ $agendamento->atendente->nome ?? '—' }}</div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="fs-11 text-uppercase text-muted mb-1">Quando</div>
                            <div class="fw-semibold">{{ $agendamento->inicio->format('d/m/Y H:i') }}</div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="fs-11 text-uppercase text-muted mb-1">Valor</div>
                            <div class="fw-bold text-success">R$ {{ number_format((float) ($agendamento->servico->valor ?? 0), 2, ',', '.') }}</div>
                        </div>
                    </div>
                    <div class="alert alert-info py-2 px-3 fs-13 mt-3 mb-0">
                        <i class="feather-info me-1"></i>
                        Ao registrar o recebimento, o atendimento é <strong>finalizado</strong> automaticamente.
                    </div>
                </div>
            </div>
        @endif

        {{-- Dados da venda. Em modo cobranca o bloco continua no DOM (o JS le e
             preenche estes campos a partir do agendamento), mas sai da tela: o
             que atender, para quem e quando ja foi decidido na agenda. --}}
        <div class="card" @if($cobrando) hidden @endif>
            <div class="card-header">
                <h5 class="card-title">Nova Venda</h5>
            </div>
            <div class="card-body">
                {{-- Toggle Serviço / Produto --}}
                <div class="row mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Tipo de Venda</label>
                        <div class="btn-group w-100" role="group">
                            <button type="button" class="btn btn-toggle {{ old('tipo_venda', 'servico') === 'servico' ? 'btn-primary' : 'btn-outline-primary' }}" data-tipo-venda="servico">
                                <i class="feather-briefcase me-1"></i> Serviço
                            </button>
                            <button type="button" class="btn btn-toggle {{ old('tipo_venda') === 'produto' ? 'btn-primary' : 'btn-outline-primary' }}" data-tipo-venda="produto">
                                <i class="feather-package me-1"></i> Produto
                            </button>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Cliente</label>
                        <div>
                            <input type="text" id="clienteSearch" class="form-control @error('cliente_id') is-invalid @enderror" placeholder="Digite o nome ou telefone do cliente..." autocomplete="off" value="{{ $clienteOld->nome ?? '' }}">
                            <input type="hidden" name="cliente_id" id="clienteHidden" value="{{ old('cliente_id') }}">
                        </div>
                        @error('cliente_id') <div class="text-danger fs-12 mt-1">{{ $message }}</div> @enderror
                    </div>
                </div>

                {{-- Card com os dados do cliente selecionado (preenchido via JS) --}}
                <div id="clienteCard" class="mb-4" style="display:none;"></div>

                {{-- Empresa da venda (indicador quando 1 empresa; seletor quando várias) --}}
                <div class="row mb-4">
                    @include('partials.sub-seletor-empresa', [
                        'valorAtual' => $empresaId,
                        'modo' => 'editar',
                        'colunaCss' => 'col-md-6',
                        'rotulo' => 'Empresa da venda',
                    ])
                </div>

                {{-- ===== CAMPOS DE SERVIÇO ===== --}}
                <div id="campos-servico" style="{{ old('tipo_venda') === 'produto' ? 'display:none;' : '' }}">
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <label class="form-label">Serviço <span class="text-danger">*</span></label>
                            <div>
                                <input type="text" id="servicoSearch" class="form-control @error('servico_id') is-invalid @enderror" placeholder="Digite o nome do serviço..." autocomplete="off" value="{{ $servicoOld->nome ?? '' }}">
                                <input type="hidden" name="servico_id" id="servicoHidden" value="{{ old('servico_id') }}">
                            </div>
                            @error('servico_id') <div class="text-danger fs-12 mt-1">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Atendente <span class="text-danger">*</span></label>
                            <select name="atendente_id" id="atendenteSelect" class="form-select @error('atendente_id') is-invalid @enderror">
                                <option value="">Selecione...</option>
                                @foreach($atendentes as $atendente)
                                <option value="{{ $atendente->id }}" {{ old('atendente_id') == $atendente->id ? 'selected' : '' }}>{{ $atendente->nomeNaLista() }}</option>
                                @endforeach
                            </select>
                            @error('atendente_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    {{-- Campos Servico Unico --}}
                    <div id="campos-unico" style="display:none;">
                        <div class="row mb-4">
                            <div class="col-md-4">
                                <label class="form-label">Data <span class="text-danger">*</span></label>
                                <input type="date" name="data" id="dataUnico" class="form-control @error('data') is-invalid @enderror" value="{{ old('data', \App\Support\Relogio::hoje()) }}" disabled>
                                @error('data') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Horário <span class="text-danger">*</span></label>
                                <input type="time" name="horario" id="horarioUnico" class="form-control @error('horario') is-invalid @enderror" value="{{ old('horario', '09:00') }}" disabled>
                                @error('horario') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                <div class="form-text"><span id="fimCalculadoUnico"></span></div>
                            </div>
                            {{-- So o que o cliente paga: a tabela vem do cadastro e o desconto e calculado. --}}
                            <div class="col-md-4" id="valorCobradoUnicoWrap" @if($cobrando) hidden @endif>
                                <label class="form-label" for="valorCobradoUnico">Valor cobrado (R$)</label>
                                <input type="number" name="valor_cobrado" id="valorCobradoUnico" class="form-control text-end @error('valor_cobrado') is-invalid @enderror" step="0.01" min="0.01" value="{{ old('valor_cobrado') }}" disabled>
                                @error('valor_cobrado') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                <div class="form-text" id="tabelaUnico"></div>
                            </div>
                        </div>
                    </div>

                    {{-- Campos Servico em Etapas --}}
                    <div id="campos-etapas" style="display:none;">
                        <div class="bg-light border rounded p-3 mb-4">
                            <div class="row g-3">
                                <div class="col-12 col-md-4">
                                    <label class="form-label fs-12 text-muted mb-1">Data de início <span class="text-danger">*</span></label>
                                    <input type="date" id="dataInicio" class="form-control" value="{{ old('data_inicio', \App\Support\Relogio::hoje()) }}" disabled>
                                </div>
                                <div class="col-6 col-md-4">
                                    <label class="form-label fs-12 text-muted mb-1">Horário <span class="text-danger">*</span></label>
                                    <input type="time" name="horario" id="horario" class="form-control @error('horario') is-invalid @enderror" value="{{ old('horario', '09:00') }}" disabled>
                                    @error('horario') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-6 col-md-4">
                                    <label class="form-label fs-12 text-muted mb-1">Qtd. de etapas <span class="text-danger">*</span></label>
                                    <input type="number" id="qtdEtapasInput" class="form-control" value="{{ old('qtd_etapas') }}" min="2" disabled>
                                </div>
                                <div class="col-12">
                                    <label class="form-label fs-12 text-muted mb-1">Dias da semana <span class="text-danger">*</span></label>
                                    <div class="d-flex flex-wrap gap-2 mt-1">
                                        @php $diasNomes = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb']; @endphp
                                        @foreach($diasNomes as $i => $dia)
                                        <input type="checkbox" class="btn-check dias-semana-check" value="{{ $i }}"
                                            id="dia{{ $i }}" autocomplete="off" {{ in_array($i, old('dias_semana', [])) ? 'checked' : '' }} disabled>
                                        <label class="btn btn-sm btn-outline-primary rounded-pill px-3" for="dia{{ $i }}">{{ $dia }}</label>
                                        @endforeach
                                    </div>
                                </div>
                                <div class="col-12 col-md-5">
                                    <label class="form-label fs-12 text-muted mb-1" for="valorTotal">Valor cobrado (R$) <span class="text-danger">*</span></label>
                                    <input type="number" name="valor_total" id="valorTotal" class="form-control text-end @error('valor_total') is-invalid @enderror" step="0.01" min="0.01" value="{{ old('valor_total') }}" disabled>
                                    @error('valor_total') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                    <div class="form-text"><span id="tabelaEtapas"></span> <span id="valorPorSessao"></span></div>
                                </div>
                            </div>
                            <div class="mt-3">
                                <button type="button" id="btnGerarPreview" class="btn btn-primary">
                                    <i class="feather-calendar me-1"></i> Gerar preview das etapas
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ===== CAMPOS DE PRODUTO (CARRINHO) ===== --}}
                <div id="campos-produto" style="{{ old('tipo_venda', 'servico') === 'servico' ? 'display:none;' : '' }}">
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <label class="form-label">Data da Venda</label>
                            <input type="date" name="data" id="dataVendaProduto" class="form-control" value="{{ old('data', \App\Support\Relogio::hoje()) }}" max="{{ \App\Support\Relogio::hoje() }}" disabled>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Observação</label>
                            <input type="text" name="observacao" class="form-control" placeholder="Observação da venda (opcional)" value="{{ old('observacao') }}" disabled>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Card Produtos da venda (visível quando tipo=produto). Grade alinhada: a linha de
             incluir e a primeira da lista; abaixo de md, a grade vira cartoes. --}}
        <div class="card mt-4" id="card-carrinho" style="{{ old('tipo_venda', 'servico') === 'servico' ? 'display:none;' : '' }}">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">Produtos da venda</h5>
                <span id="carrinhoContador" class="badge bg-soft-primary text-primary d-none"></span>
            </div>
            <div class="card-body pt-3">
                <div class="mn-carrinho-linha mn-carrinho-cabecalho d-none d-md-grid" aria-hidden="true">
                    <div>Produto</div>
                    <div>Qtd</div>
                    <div>Cobrado</div>
                    <div>Desconto</div>
                    <div>Total</div>
                    <div></div>
                </div>

                {{-- Incluir: produto + quantidade + preco (vem com a tabela) + botao --}}
                <div class="mn-incluir mn-carrinho-linha">
                    <div>
                        <span class="mn-incluir-titulo"><i class="feather-plus me-1"></i>Incluir produto</span>
                        <label class="mn-incluir-rotulo" for="produtoSearch">Produto</label>
                        <div>
                            <input type="text" id="produtoSearch" class="form-control" placeholder="Digite o nome do produto..." autocomplete="off" disabled>
                            <input type="hidden" id="produtoHidden" value="">
                        </div>
                    </div>
                    <div>
                        <label class="mn-incluir-rotulo" for="produtoQtd">Qtd</label>
                        <input type="number" id="produtoQtd" class="form-control mn-campo-qtd" value="1" min="1" disabled>
                    </div>
                    <div>
                        <label class="mn-incluir-rotulo" for="produtoPreco">Preço</label>
                        <input type="number" id="produtoPreco" class="form-control mn-campo-valor" step="0.01" min="0" placeholder="tabela" disabled>
                    </div>
                    <div class="mn-incluir-vazio"></div>
                    <div class="mn-incluir-acao">
                        <button type="button" id="btnAdicionarProduto" class="btn btn-primary" disabled>
                            <i class="feather-plus me-1"></i>Incluir
                        </button>
                    </div>
                </div>

                {{-- Estado vazio (sem itens) --}}
                <div id="carrinhoVazioBlock" class="text-center text-muted py-4">
                    <div class="fw-semibold text-dark">Nenhum item adicionado</div>
                    <div class="fs-13">Busque um produto acima para começar.</div>
                </div>

                {{-- Itens — computador (grade) e celular (cartoes), montados pelo JS --}}
                <div class="d-none" id="carrinhoTabelaWrap"></div>
                <div class="d-none" id="carrinhoCards"></div>
            </div>
        </div>

        {{-- Hidden inputs montados pelo JS antes do submit --}}
        <div id="carrinhoHiddenInputs"></div>

        {{-- Preview das etapas — logo após a configuração do serviço, antes do pagamento --}}
        <div class="card mt-4" id="previewCard" style="display:none;">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">Preview das etapas</h5>
                <span id="qtdEtapasBadge" class="badge bg-soft-primary text-primary"></span>
            </div>
            <div class="card-body">
                <p class="text-muted fs-13 mb-3">
                    <i class="feather-edit-2 me-1"></i>
                    Ajuste a data e o horário de cada sessão antes de salvar. O dia da semana e o término recalculam automaticamente.
                </p>

                {{-- Aviso de sessões repetidas (mostrado via JS ao detectar duplicatas) --}}
                <div class="alert alert-danger d-flex align-items-center d-none" id="avisoEtapasDuplicadas">
                    <i class="feather-alert-triangle me-2"></i>
                    <span>Há sessões com a mesma data e horário (destacadas em vermelho). Ajuste-as para concluir a venda.</span>
                </div>

                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0" id="tabelaSessoes">
                        <thead class="position-sticky top-0 bg-white" style="z-index:1;">
                            <tr class="text-muted fs-12 text-uppercase">
                                <th style="width:8%;">#</th>
                                <th style="width:22%;">Dia</th>
                                <th style="width:30%;">Data</th>
                                <th style="width:22%;">Início</th>
                                <th style="width:18%;">Fim</th>
                            </tr>
                        </thead>
                        <tbody id="sessoesTbody"></tbody>
                    </table>
                </div>

                {{-- Resumo (Total + valor por etapa) --}}
                <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top" id="resumoEtapas">
                    <span class="text-muted fs-13" data-cel="resumo-etapa"></span>
                    <span class="fw-semibold text-dark">Total
                        <span class="fw-bold fs-4 ms-1" data-cel="resumo-total" style="color:var(--cor-destaque);">R$ 0,00</span>
                    </span>
                </div>
            </div>
        </div>

        {{-- Recebimentos --}}
        <div class="card mt-4" id="cardPagamento">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h5 class="card-title mb-0">Recebimentos</h5>
                {{-- Totais como etiquetas, sempre a vista --}}
                <div class="mn-pilulas" id="recebResumo">
                    <label class="mn-pilula" for="mesReferencia">
                        Competência
                        <input type="month" name="mes_referencia" id="mesReferencia"
                               class="@error('mes_referencia') is-invalid @enderror"
                               value="{{ old('mes_referencia', \App\Support\Relogio::agora()->format('Y-m')) }}" required>
                    </label>
                    <span class="mn-pilula">Total <b id="recebTotalVenda">R$ 0,00</b></span>
                    <span class="mn-pilula">Recebido <b id="recebTotalInformado">R$ 0,00</b></span>
                    <span class="mn-pilula"><span id="recebDiferencaRotulo">Falta</span> <b class="fw-bold text-muted" id="recebDiferenca">R$ 0,00</b></span>
                </div>
            </div>
            <div class="card-body">
                <span id="pagamentoAvisoInline" class="badge bg-soft-warning text-warning mb-3" style="display:none;">
                    <i class="feather-alert-circle me-1"></i><span id="pagamentoAvisoTexto"></span>
                </span>
                @error('mes_referencia') <div class="text-danger fs-13 mb-2">{{ $message }}</div> @enderror

                {{-- Estado vazio --}}
                <div id="recebVazio" class="text-muted fs-13 mb-3">
                    <i class="feather-info me-1"></i>Nenhum recebimento adicionado. Escolha a forma no quadro abaixo.
                </div>

                {{-- Itens de recebimento (montados pelo JS) --}}
                <div id="recebimentosLista"></div>

                {{-- Adicionar forma (some no crediário): forma + valor + parcelas + adicionar --}}
                <div class="mn-incluir mt-2" id="recebToolbar">
                    <span class="mn-incluir-titulo"><i class="feather-plus me-1"></i>Adicionar forma de recebimento</span>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-md-5">
                            <label class="mn-incluir-rotulo" for="recebFormaBusca">Forma</label>
                            <div class="position-relative">
                                <input type="text" id="recebFormaBusca" class="form-control" placeholder="Buscar forma de pagamento..." autocomplete="off">
                                <div id="recebDropdown" class="border rounded bg-white shadow-sm py-1" style="display:none;position:absolute;z-index:1050;left:0;right:0;top:100%;max-height:220px;overflow:auto;"></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="mn-incluir-rotulo" for="recebValorNovo">Valor (R$)</label>
                            <input type="number" step="0.01" min="0.01" id="recebValorNovo" class="form-control text-end" placeholder="0,00">
                        </div>
                        {{-- Parcelas no cartão: só quando a forma escolhida é de parcelamento --}}
                        <div class="col-6 col-md-2" id="recebParcelasNovoWrap" style="display:none;">
                            <label class="mn-incluir-rotulo" for="recebParcelasNovo">
                                Parcelas
                                <x-label-info content="Em quantas vezes o cliente parcelou no cartão. Define a agenda dos recebíveis. O cliente já está quitado — quem recebe parcelado é a loja." />
                            </label>
                            <input type="number" min="1" step="1" id="recebParcelasNovo" class="form-control" value="1">
                        </div>
                        <div class="col-12 col-md-2 ms-md-auto">
                            <button type="button" id="btnAdicionarRecebimento" class="btn btn-primary w-100">
                                <i class="feather-plus me-1"></i>Adicionar
                            </button>
                        </div>
                    </div>
                    <div id="recebToolbarAviso" class="text-danger fs-13 mt-2" style="display:none;"></div>
                </div>

                {{-- Total já coberto: barra fica inativa --}}
                <div id="recebCompletoInfo" class="alert alert-success py-2 px-3 fs-13 mt-3 mb-0" style="display:none;">
                    <i class="feather-info me-1"></i>Total da venda já coberto pelos recebimentos. Exclua um item para adicionar ou trocar uma forma.
                </div>

                {{-- Campos do crediário (a prazo): visíveis só quando a forma escolhida é crediário --}}
                <div class="row g-3 mt-1" id="crediarioCampos" style="display:none;">
                    <div class="col-12 col-sm-6 col-md-4" id="parcelasWrapper">
                        <label class="form-label" for="numeroParcelas">Número de Parcelas <span class="text-danger">*</span></label>
                        <input type="number" min="2" max="24" step="1" name="numero_parcelas" id="numeroParcelas"
                               class="form-control @error('numero_parcelas') is-invalid @enderror"
                               value="{{ old('numero_parcelas', 2) }}">
                        <div class="form-text" id="valorPorParcelaHint"></div>
                        @error('numero_parcelas') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-12 col-sm-6 col-md-4" id="primeiroVencimentoWrapper">
                        <label class="form-label" for="primeiroVencimento">Primeiro Vencimento <span class="text-danger">*</span></label>
                        <input type="date" name="primeiro_vencimento" id="primeiroVencimento"
                               class="form-control @error('primeiro_vencimento') is-invalid @enderror"
                               value="{{ old('primeiro_vencimento', \App\Support\Relogio::agora()->addDays(30)->format('Y-m-d')) }}"
                               min="{{ \App\Support\Relogio::hoje() }}">
                        @error('primeiro_vencimento') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-12 col-sm-6 col-md-4" id="formaRecebimentoPrazoWrapper">
                        <label class="form-label" for="formaRecebimentoPrazoSelect">
                            Forma de Recebimento <span class="text-danger">*</span>
                            <x-label-info content="Como as parcelas serão cobradas do cliente.<br><b>Carnê</b>: controle manual — cada parcela é recebida e baixada aqui no sistema.<br><br>Novas formas (boleto registrado, Pix parcelado) serão adicionadas no futuro." />
                        </label>
                        <select name="forma_recebimento_prazo" id="formaRecebimentoPrazoSelect"
                                class="form-select @error('forma_recebimento_prazo') is-invalid @enderror">
                            @foreach(\App\Enums\FormaRecebimentoPrazo::cases() as $f)
                                <option value="{{ $f->value }}" {{ old('forma_recebimento_prazo', 'carne') === $f->value ? 'selected' : '' }}>{{ $f->label() }}</option>
                            @endforeach
                        </select>
                        @error('forma_recebimento_prazo') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-12" id="parceladoAviso">
                        <small class="text-muted">
                            <i class="feather-info me-1"></i>
                            A venda entra em <strong>Contas a Receber</strong> com as parcelas listadas abaixo.
                            Cada parcela é recebida e baixada individualmente.
                        </small>
                    </div>
                </div>

                @error('recebimentos')
                    <div class="alert alert-danger mt-3 mb-0 fs-13"><i class="feather-alert-triangle me-1"></i>{{ $message }}</div>
                @enderror
            </div>
        </div>

        {{-- Preview das parcelas (só quando condicao=a_prazo) --}}
        <div class="card mt-4" id="previewCarneCard" style="display:none;">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">Preview das Parcelas <span id="previewCarneBadge" class="badge bg-warning ms-2"></span></h5>
                <span id="carneDiferencaBadge" class="badge bg-soft-danger text-danger" style="display:none;">
                    <i class="feather-alert-circle me-1"></i><span id="carneDiferencaTexto"></span>
                </span>
            </div>
            <div class="card-body">
                <p class="text-muted fs-13 mb-3" id="previewCarneInfo">
                    Ajuste valor, vencimento e competência de cada parcela se necessário. A soma precisa bater com o total da venda.
                </p>
                <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                    <table class="table table-hover mb-0 align-middle" id="tabelaCarne">
                        <thead class="position-sticky top-0 bg-white" style="z-index:1;">
                            <tr>
                                <th style="width:60px;">#</th>
                                <th>Vencimento</th>
                                <th>Competência</th>
                                <th class="text-end">Valor</th>
                            </tr>
                        </thead>
                        <tbody id="carneTbody"></tbody>
                        <tfoot>
                            <tr class="fw-semibold">
                                <td colspan="3" class="text-end">Total:</td>
                                <td class="text-end" id="carneTotalFoot">R$ 0,00</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        </div>{{-- /coluna principal --}}

        {{-- Resumo da venda: fixo a direita no computador (>= xl); no celular fica no fim da
             pagina e o botao principal vai para a faixa do rodape. Preenchido pelo JS. --}}
        <div class="col-12 col-xl-4 col-xxl-3">
            <div class="card mn-resumo-venda mb-0" id="resumoVenda">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0">Resumo da venda</h5>
                    <span id="resumoQtd" class="badge bg-soft-primary text-primary d-none"></span>
                </div>
                <div class="card-body">
                    <div class="mn-resumo-linha"><span class="text-muted">Total de tabela</span><span id="resumoTabela">R$ 0,00</span></div>
                    <div class="mn-resumo-linha text-danger d-none" id="resumoDescontoLinha"><span>Desconto</span><span id="resumoDesconto"></span></div>
                    <div class="mn-resumo-linha text-success d-none" id="resumoAcrescimoLinha"><span>Acréscimo</span><span id="resumoAcrescimo"></span></div>
                    <hr class="my-3">
                    <div class="mn-resumo-linha align-items-baseline"><span class="fw-bold text-dark">Total</span><span class="mn-resumo-total" id="resumoTotal">R$ 0,00</span></div>

                    <div class="mn-limite d-none" id="resumoLimite" data-estado="neutro" role="status" aria-live="polite">
                        <div id="resumoLimiteTexto"></div>
                        <div class="mn-limite-barra d-none" id="resumoLimiteBarra"><i></i><b></b></div>
                    </div>

                    {{-- Pedido de aprovacao do desconto: espera, resposta e o que fazer (venda-aprovacao.js) --}}
                    @unless($cobrando)
                    <div class="mn-aprovacao" id="aprovacaoPainel" tabindex="-1" hidden>
                        <div role="status" aria-live="polite">
                            <div class="mn-aprovacao-titulo" data-aprovacao="titulo"></div>
                            <div data-aprovacao="texto"></div>
                        </div>
                        <div class="mn-aprovacao-tempo" data-aprovacao="tempo"></div>
                        <div class="mn-aprovacao-erro" data-aprovacao="erro" role="alert" hidden></div>
                    </div>
                    @endunless

                    <x-form-botoes :voltar="$cobrando ? route('agenda.index') : route('vendas.index')" salvar-texto="Salvar venda" />

                    @unless($cobrando)
                    <div class="mn-aprovacao-acoes" data-aprovacao="acoes" hidden>
                        <button type="button" class="btn btn-light" data-aprovacao-editar><i class="feather-edit-2 me-2"></i>Editar venda</button>
                        <button type="button" class="btn btn-outline-danger" data-aprovacao-desistir><i class="feather-x me-2"></i>Desistir da venda</button>
                    </div>
                    @endunless
                </div>
            </div>
        </div>
        </div>{{-- /row --}}

        {{-- Faixa fixa no rodape (abaixo de xl): total, desconto x limite e o botao principal --}}
        <div class="mn-rodape-venda" data-rodape-venda data-estado="neutro">
            <div class="mn-rodape-topo">
                <button type="button" class="mn-rodape-total" id="rodapeTotal" aria-controls="resumoVenda" title="Ver o resumo da venda">R$ 0,00 <i class="feather-chevron-up fs-14"></i></button>
                <span class="mn-rodape-desconto" id="rodapeDesconto"></span>
                <span class="mn-rodape-aprovacao" id="rodapeAprovacao"></span>
            </div>
            <div class="mn-limite-barra d-none" id="rodapeBarra"><i></i><b></b></div>
            <button type="submit" class="btn btn-primary" id="btnSalvarRodape"><i class="feather-save me-2"></i>Salvar venda</button>
            @unless($cobrando)
            <button type="button" class="btn btn-light mn-rodape-editar" data-aprovacao-editar><i class="feather-edit-2 me-2"></i>Editar venda</button>
            @endunless
        </div>
    </form>
@endsection

@php
    $formasJs = $formas->map(fn ($f) => [
        'id' => $f->id,
        'empresa_id' => $f->empresa_id,
        'nome' => $f->nome,
        'gera_recebivel' => (bool) $f->gera_recebivel,
        'permite_parcelas' => (bool) $f->permite_parcelas,
        'max_parcelas' => $f->max_parcelas,
        'forca_a_prazo' => $f->tipo->forcaAPrazo(),
    ])->values();
@endphp

@push('js')
<script @nonce>
window.vendaCreateConfig = {
    itensOld: @json($itensOld ?? []),
    clienteSelecionado: @json($clienteSelecionado ?? null),
    servicoOld: @if($servicoOld ?? false) {
        id: {{ $servicoOld->id }},
        nome: @json($servicoOld->nome),
        tipo: @json($servicoOld->tipo->value),
        valor: {{ $servicoOld->valor }},
        duracao: {{ $servicoOld->duracao }},
        qtd_etapas: {{ $servicoOld->qtd_etapas ?? 'null' }},
    } @else null @endif,
    oldDatas: @json(old('datas', [])),
    oldHorarios: @json(old('horarios', [])),
    agendamento: @if($cobrando) {
        id: {{ $agendamento->id }},
        cliente_id: {{ $agendamento->cliente_id }},
        atendente_id: {{ $agendamento->atendente_id }},
        atendente_nome: @json($agendamento->atendente->nome ?? ''),
        data: @json($agendamento->inicio->format('Y-m-d')),
        horario: @json($agendamento->inicio->format('H:i')),
        servico: {
            id: {{ $agendamento->servico_id }},
            nome: @json($agendamento->servico->nome ?? ''),
            tipo: @json($agendamento->servico->tipo->value ?? 'unico'),
            valor: {{ (float) ($agendamento->servico->valor ?? 0) }},
            duracao: {{ (int) ($agendamento->servico->duracao ?? 0) }},
            qtd_etapas: null,
        },
    } @else null @endif,
    // Limite de desconto de quem vende (%). null = sem limite (Admin). A tela so avisa; o
    // servidor confere de novo ao gravar.
    limiteDesconto: @json($limiteDesconto),
    formas: @json($formasJs),
    empresaId: @json($empresaId),
    recebimentosOld: @json(array_values(old('recebimentos', []))),
    // Parcelas do carne ajustadas a mao (valor, vencimento, competencia).
    parcelasOld: @json(array_values((array) old('parcelas', []))),
    // Pedido de aprovacao de desconto em aberto desta pessoa (null = nenhum).
    pedido: @json($pedido),
    pagamentoDefaults: {
        primeiroVencimento: @json(\App\Support\Relogio::agora()->addDays(30)->format('Y-m-d')),
        mesReferencia: @json(\App\Support\Relogio::agora()->format('Y-m')),
    },
    urls: {
        servicos: '{{ route('servicos.buscar') }}',
        clientes: '{{ route('clientes.buscar') }}',
        produtos: '{{ route('produtos.buscar') }}',
        // `vendas/aprovacoes`: + `/{id}/situacao` e `/{id}/cancelar`.
        aprovacoes: '{{ route('vendas.aprovacao.pedir') }}',
        vendas: '{{ route('vendas.index') }}',
    },
};
</script>
@vite('resources/js/venda-create.js')
@endpush
