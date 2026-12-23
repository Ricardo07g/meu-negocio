<?php

declare(strict_types=1);

namespace App\Modules\Venda\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\AprovacaoInformada;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use App\Modules\Venda\Requests\CriarVendaRequest;
use App\Modules\Venda\Services\{AprovacoesDeDesconto, VendaService};
use App\Modules\Venda\Support\{LeitorDaVenda, VendaLida};
use App\Support\{ContextoEmpresa, Relogio};
use App\Traits\{DefineEmpresaDeCriacao, TratamentoErros};
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request, Response};
use Illuminate\View\View;
use LogicException;

class VendaController extends Controller
{
    use DefineEmpresaDeCriacao;
    use TratamentoErros;

    public function __construct(
        private VendaService $service,
        private LeitorDaVenda $leitor,
        private AprovacoesDeDesconto $aprovacoes,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        try {
            $this->authorize('viewAny', Agendamento::class);

            $filtros = $request->only([
                'q', 'periodo_preset', 'data_inicio', 'data_fim', 'tipo',
                'situacao_pagamento', 'forma_pagamento', 'status_venda',
                'atendente_id', 'valor_min', 'valor_max',
            ]);

            $vendas = $this->service->listar($filtros);

            $empresaId = ContextoEmpresa::resolver();

            // Filtro do que ja foi vendido: inclui quem foi inativado (ADR-0038).
            $atendentes = Usuario::atendentesDoContexto($empresaId, incluirInativos: true)
                ->orderBy('nome')->get();

            $formas = FormaPagamento::ativos()->orderBy('nome')->get();

            return view('venda::index', compact('vendas', 'filtros', 'atendentes', 'formas'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar vendas');
        }
    }

    /**
     * Tela de venda. Com `?agendamento={id}` entra em modo cobranca: o
     * atendimento ja existe na agenda, entao cliente/servico/horario viram
     * resumo travado e so o bloco de recebimento e preenchido.
     */
    public function create(Request $request): View|RedirectResponse
    {
        try {
            $this->authorize('create', Agendamento::class);

            // `old()` mantem o modo cobranca vivo quando a validacao devolve o
            // form (o back nem sempre carrega a query string original).
            $agendamentoId = $request->query('agendamento') ?? old('agendamento_id');

            $agendamento = null;
            if ($agendamentoId) {
                $agendamento = Agendamento::with(['cliente', 'servico', 'atendente'])
                    ->findOrFail((int) $agendamentoId);
                $this->authorize('update', $agendamento);

                if ($agendamento->foiCobrado()) {
                    return redirect()->route('agenda.index')
                        ->with('erro', 'Este atendimento já tem uma cobrança registrada.');
                }
            }

            // Cobrando, a venda pertence a empresa do atendimento — nao ao
            // contexto da listagem, que pode estar em outra unidade.
            $empresaId = $agendamento->empresa_id ?? ContextoEmpresa::resolver();
            $atendentes = Usuario::atendentesDoContexto($empresaId)->orderBy('nome')->get();
            // Cobrando um atendimento de quem foi inativado: ele segue sendo o atendente (ADR-0038).
            if ($agendamento?->atendente && ! $atendentes->contains('id', $agendamento->atendente_id)) {
                $atendentes->push($agendamento->atendente);
            }

            // Pedido de desconto em aberto (ADR-0040): a venda volta inteira, no mesmo estado. Vem antes
            // de qualquer `old()` daqui para baixo.
            [$pedido, $unidadeDoOutroPedido] = $agendamento === null ? $this->retomarPedido($request, $empresaId) : [null, null];

            $clienteOld = old('cliente_id') ? Cliente::find(old('cliente_id')) : null;
            // Mesmo recorte da busca de clientes: a ficha completa so para quem ve clientes.
            $clienteSelecionado = $clienteOld === null ? null
                : ($request->user()?->can('viewAny', Cliente::class)
                    ? $clienteOld->dadosParaCard()
                    : $clienteOld->dadosParaEscolha());
            $servicoOld = old('servico_id') ? Servico::find(old('servico_id')) : null;

            $itensOld = [];
            foreach ((array) old('itens', []) as $item) {
                $produto = isset($item['produto_id']) ? Produto::find($item['produto_id']) : null;
                if ($produto) {
                    // A tabela vem sempre do cadastro; so o cobrado volta do formulario.
                    $itensOld[] = [
                        'produto_id' => $produto->id,
                        'nome' => $produto->nome,
                        'imagem_thumb_url' => $produto->imagem_thumb_url,
                        'quantidade' => (int) ($item['quantidade'] ?? 1),
                        'valor_tabela' => (float) $produto->valor_venda,
                        'valor_cobrado' => is_numeric($item['valor_cobrado'] ?? null) ? (float) $item['valor_cobrado'] : (float) $produto->valor_venda,
                    ];
                }
            }

            // Formas de TODAS as empresas acessíveis (não só a de contexto): a tela
            // tem sub-seletor de empresa e o JS filtra as formas pela empresa escolhida.
            $empresasAtuais = (array) session('empresas_atuais', []);
            $formas = FormaPagamento::withoutGlobalScope('empresa')
                ->when($empresasAtuais !== [], fn ($q) => $q->whereIn('empresa_id', $empresasAtuais))
                ->ativos()
                ->orderBy('nome')
                ->get();

            // Limite de desconto de quem vende, para o resumo da tela avisar antes de salvar. O
            // servidor confere de novo ao gravar (VendaService): a tela so antecipa a recusa.
            $limiteDesconto = $request->user()->limiteDeDesconto();

            return view('venda::create', compact('atendentes', 'empresaId', 'clienteOld', 'clienteSelecionado', 'servicoOld', 'itensOld', 'formas', 'agendamento', 'limiteDesconto', 'pedido', 'unidadeDoOutroPedido'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de venda');
        }
    }

    /**
     * O pedido de desconto em aberto desta pessoa: o formulario guardado vira `old()` so nesta
     * requisicao. Se a tela e de outra unidade, voltou com o erro de OUTRA venda ou foi aberta por "Nova
     * Venda" (`?nova=1`: chegou outro cliente), nada e trocado: so a unidade do pedido, para o aviso com
     * o caminho ate ele.
     *
     * @return array{array{id: int, situacao: string, aprovador: string|null, motivo_recusa: string|null, segundos_restantes: int}|null, int|null}
     */
    private function retomarPedido(Request $request, ?int $empresaId): array
    {
        /** @var Usuario $vendedor */
        $vendedor = $request->user();
        $pedido = $this->aprovacoes->vivaDe($vendedor);

        // Quem perdeu o acesso a unidade do pedido nao grava mais nela: ele vence sozinho.
        if ($pedido === null || ! in_array($pedido->empresa_id, array_map('intval', (array) session('empresas_atuais', [])), true)) {
            return [null, null];
        }

        $outraUnidade = $empresaId !== null && $empresaId !== $pedido->empresa_id;
        $outraVenda = $request->session()->hasOldInput() ? (int) old('aprovacao_id') !== $pedido->id : $request->boolean('nova');

        if ($outraUnidade || $outraVenda) {
            return [null, $pedido->empresa_id];
        }

        $request->session()->now('_old_input', ['empresa_id' => $pedido->empresa_id] + ($pedido->formulario ?? []));

        return [$pedido->resumoParaQuemPediu(), null];
    }

    public function store(CriarVendaRequest $request): RedirectResponse|JsonResponse
    {
        try {
            $empresaId = $request->empresaDaVenda();

            return $this->naUnidade($empresaId, fn () => $this->processarVenda($request, $empresaId));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao registrar venda');
        }
    }

    /**
     * Le o formulario (LeitorDaVenda), valida pre-requisitos (caixa aberto para vendas a vista) e
     * delega a criacao ao service conforme o tipo de venda.
     */
    private function processarVenda(CriarVendaRequest $request, int $empresaId): RedirectResponse
    {
        $venda = $this->leitor->ler($request, $empresaId);
        $this->leitor->exigirCaixaAberto($venda);

        $pagamento = $venda->pagamento;
        $aprovacao = $request->filled('aprovacao_id')
            ? new AprovacaoInformada((int) $request->validated('aprovacao_id'), $empresaId)
            : null;

        if ($venda->tipo === VendaLida::PRODUTO) {
            $this->service->criarVendaProduto(
                cliente_id: $venda->clienteId,
                itens: $venda->itens,
                condicao: $pagamento->condicao,
                mesReferencia: $venda->mesReferencia,
                recebimentos: $pagamento->recebimentos,
                numeroParcelas: $pagamento->numeroParcelas,
                primeiroVencimento: $pagamento->primeiroVencimento,
                data: $venda->data,
                observacao: $venda->observacao,
                parcelasPersonalizadas: $pagamento->parcelasPersonalizadas,
                formaRecebimentoPrazo: $pagamento->formaRecebimentoPrazo,
                aprovacao: $aprovacao,
            );

            return redirect()->route('vendas.index')->with('sucesso', 'Venda de produto registrada com sucesso.');
        }

        // Cobranca de atendimento existente: nao cria agendamento, so o titulo (e finaliza).
        if ($agendamento = $venda->emCobranca) {
            $this->authorize('update', $agendamento);

            $this->service->cobrarAtendimento(
                agendamento: $agendamento,
                condicao: $pagamento->condicao,
                mesReferencia: $venda->mesReferencia,
                recebimentos: $pagamento->recebimentos,
                numeroParcelas: $pagamento->numeroParcelas,
                primeiroVencimento: $pagamento->primeiroVencimento,
                parcelasPersonalizadas: $pagamento->parcelasPersonalizadas,
                formaRecebimentoPrazo: $pagamento->formaRecebimentoPrazo,
            );

            return redirect()->route('agenda.index', ['data' => $agendamento->inicio->format('Y-m-d')])
                ->with('sucesso', 'Atendimento cobrado e finalizado.');
        }

        // A venda respeita o expediente da unidade como a agenda respeita. Aqui
        // ainda nao ha o "agendar mesmo assim?" da agenda: quem tem autoridade
        // para encaixar passa direto (e o agendamento nasce marcado), quem nao
        // tem recebe a mesma recusa com a janela na mensagem.
        $encaixe = (bool) $request->user()->can('agendamento.forcar_horario');

        if ($venda->etapas !== null) {
            $this->service->criarEtapas(
                data: $venda->etapas,
                condicao: $pagamento->condicao,
                mesReferencia: $venda->mesReferencia,
                recebimentos: $pagamento->recebimentos,
                numeroParcelas: $pagamento->numeroParcelas,
                primeiroVencimento: $pagamento->primeiroVencimento,
                parcelasPersonalizadas: $pagamento->parcelasPersonalizadas,
                formaRecebimentoPrazo: $pagamento->formaRecebimentoPrazo,
                forcarHorario: $encaixe,
                aprovacao: $aprovacao,
            );

            return redirect()->route('vendas.index')->with('sucesso', 'Serviço em etapas vendido com sucesso! Agendamentos criados.');
        }

        $this->service->criarUnico(
            data: $venda->agendamento ?? throw new LogicException('Venda de serviço sem agendamento.'),
            condicao: $pagamento->condicao,
            mesReferencia: $venda->mesReferencia,
            recebimentos: $pagamento->recebimentos,
            numeroParcelas: $pagamento->numeroParcelas,
            primeiroVencimento: $pagamento->primeiroVencimento,
            parcelasPersonalizadas: $pagamento->parcelasPersonalizadas,
            formaRecebimentoPrazo: $pagamento->formaRecebimentoPrazo,
            forcarHorario: $encaixe,
            valorCobrado: $venda->valorCobrado,
            aprovacao: $aprovacao,
        );

        return redirect()->route('vendas.index')->with('sucesso', 'Agendamento criado com sucesso.');
    }

    public function cancelarUnico(Agendamento $agendamento): RedirectResponse
    {
        try {
            $this->authorize('cancel', $agendamento);
            $this->service->cancelarUnico($agendamento);

            return redirect()->route('vendas.index')->with('sucesso', 'Agendamento cancelado.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao cancelar venda de serviço único');
        }
    }

    public function cancelarEtapas(VendaEtapas $etapas): RedirectResponse
    {
        try {
            $this->authorize('cancel', $etapas);
            $this->service->cancelarEtapas($etapas);

            return redirect()->route('vendas.index')->with('sucesso', 'Venda em etapas cancelada. Agendamentos pendentes foram cancelados.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao cancelar venda em etapas');
        }
    }

    public function cancelarProduto(VendaProduto $vendaProduto): RedirectResponse
    {
        try {
            $this->authorize('cancel', $vendaProduto);
            $this->service->cancelarVendaProduto($vendaProduto);

            return redirect()->route('vendas.index')->with('sucesso', 'Venda cancelada. Estoque devolvido e pagamento estornado.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao cancelar venda de produto');
        }
    }

    public function show(string $tipo, int $id): View|RedirectResponse
    {
        try {
            $venda = $this->service->detalhar($tipo, $id);
            $this->authorize('view', $venda->model);

            return view('venda::show', compact('venda'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao abrir detalhes da venda');
        }
    }

    public function excluirUnico(Agendamento $agendamento): RedirectResponse
    {
        try {
            $this->authorize('delete', $agendamento);
            $this->service->removerUnico($agendamento);

            return redirect()->route('vendas.index')->with('sucesso', 'Venda removida. Lançamentos desfeitos.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao remover venda de serviço único');
        }
    }

    public function excluirEtapas(VendaEtapas $etapas): RedirectResponse
    {
        try {
            $this->authorize('delete', $etapas);
            $this->service->removerEtapas($etapas);

            return redirect()->route('vendas.index')->with('sucesso', 'Venda removida. Lançamentos desfeitos.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao remover venda em etapas');
        }
    }

    public function excluirProduto(VendaProduto $vendaProduto): RedirectResponse
    {
        try {
            $this->authorize('delete', $vendaProduto);
            $this->service->removerVendaProduto($vendaProduto);

            return redirect()->route('vendas.index')->with('sucesso', 'Venda removida. Lançamentos desfeitos.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao remover venda de produto');
        }
    }

    public function recibo(string $tipo, int $id): Response|RedirectResponse
    {
        try {
            $dados = match ($tipo) {
                'unico' => $this->dadosReciboUnico($id),
                'etapas' => $this->dadosReciboEtapas($id),
                'produto' => $this->dadosReciboProduto($id),
                default => abort(404, 'Tipo de venda inválido'),
            };

            // A empresa do comprovante vem do proprio registro da venda (nao da
            // empresa-padrao de quem imprime) — ver 'empresa' em cada dadosRecibo*.
            $pdf = Pdf::loadView('venda::recibo', array_merge($dados, [
                'tipo' => $tipo,
            ]));

            return $pdf->stream("recibo-{$tipo}-{$id}.pdf");
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao gerar recibo');
        }
    }

    private function dadosReciboUnico(int $id): array
    {
        $agendamento = Agendamento::with(['empresa', 'cliente', 'servico', 'atendente', 'pagamento.parcelas.baixas'])->findOrFail($id);
        $this->authorize('view', $agendamento);
        $pagamento = $agendamento->pagamento;
        // O cobrado e o titulo; a tabela, quando gravada, mostra o desconto/acrescimo.
        $valor = (float) ($pagamento->valor_total ?? $agendamento->servico->valor ?? 0);
        $tabela = $pagamento?->valor_tabela !== null ? (float) $pagamento->valor_tabela : $valor;
        $desconto = $pagamento?->valorDoDesconto() ?? 0.0;
        $acrescimo = $pagamento?->valorDoAcrescimo() ?? 0.0;

        return [
            'empresa' => $agendamento->empresa,
            'numero' => $agendamento->id,
            'tipoLabel' => 'Serviço Único',
            'statusLabel' => $agendamento->status->label(),
            // `created_at` e instante em UTC: a data da venda e a do relogio de quem vendeu.
            'dataVenda' => Relogio::local($agendamento->created_at),
            'cliente' => $agendamento->cliente,
            'atendente' => $agendamento->atendente,
            'atendenteLabel' => 'Atendente',
            'servico' => $agendamento->servico,
            'inicio' => $agendamento->inicio,
            'fim' => $agendamento->fim,
            'itens' => collect(),
            'etapas' => null,
            'qtdEtapas' => null,
            'etapasRealizadas' => null,
            'subtotal' => $desconto > 0 || $acrescimo > 0 ? $tabela : null,
            'desconto' => $desconto,
            'acrescimo' => $acrescimo,
            'valorTotal' => $valor,
            'pagamento' => $pagamento,
        ];
    }

    private function dadosReciboEtapas(int $id): array
    {
        $etapas = VendaEtapas::with(['empresa', 'cliente', 'servico', 'atendente', 'agendamentos', 'pagamento.parcelas.baixas'])->findOrFail($id);
        $this->authorize('view', $etapas);
        $subtotal = $etapas->valor_total + $etapas->desconto - $etapas->acrescimo;

        return [
            'empresa' => $etapas->empresa,
            'numero' => $etapas->id,
            'tipoLabel' => 'Serviço em Etapas',
            'statusLabel' => $etapas->status->label(),
            'dataVenda' => Relogio::local($etapas->created_at),
            'cliente' => $etapas->cliente,
            'atendente' => $etapas->atendente,
            'atendenteLabel' => 'Atendente',
            'servico' => $etapas->servico,
            'inicio' => null,
            'fim' => null,
            'itens' => collect(),
            'etapas' => $etapas->agendamentos->sortBy('inicio')->values(),
            'qtdEtapas' => $etapas->qtd_etapas,
            'etapasRealizadas' => $etapas->etapasRealizadas(),
            'subtotal' => $etapas->desconto > 0 || $etapas->acrescimo > 0 ? $subtotal : null,
            'desconto' => (float) $etapas->desconto,
            'acrescimo' => (float) $etapas->acrescimo,
            'valorTotal' => (float) $etapas->valor_total,
            'pagamento' => $etapas->pagamento,
        ];
    }

    private function dadosReciboProduto(int $id): array
    {
        $venda = VendaProduto::with(['empresa', 'cliente', 'usuario', 'itens.produto', 'pagamento.parcelas.baixas'])->findOrFail($id);
        $this->authorize('view', $venda);

        return [
            'empresa' => $venda->empresa,
            'numero' => $venda->id,
            'tipoLabel' => 'Venda de produtos',
            'statusLabel' => $venda->status->label(),
            'dataVenda' => $venda->data ?? Relogio::local($venda->created_at),
            'cliente' => $venda->cliente,
            'atendente' => $venda->usuario,
            'atendenteLabel' => 'Vendedor',
            'servico' => null,
            'inicio' => null,
            'fim' => null,
            'itens' => $venda->itens,
            'etapas' => null,
            'qtdEtapas' => null,
            'etapasRealizadas' => null,
            'subtotal' => (float) $venda->subtotal,
            'desconto' => (float) $venda->desconto,
            'acrescimo' => (float) $venda->acrescimo,
            'valorTotal' => (float) $venda->valor_total,
            'pagamento' => $venda->pagamento,
        ];
    }
}
