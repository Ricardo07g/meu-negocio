<?php

declare(strict_types=1);

namespace App\Modules\Venda\Controllers;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo};
use App\Http\Controllers\Controller;
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\{RecebimentoData, VenderEtapasData};
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use App\Modules\Venda\Requests\CriarVendaRequest;
use App\Modules\Venda\Services\VendaService;
use App\Support\{ContextoEmpresa, Relogio};
use App\Traits\{DefineEmpresaDeCriacao, TratamentoErros};
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\{RedirectResponse, Request, Response};
use Illuminate\View\View;

class VendaController extends Controller
{
    use DefineEmpresaDeCriacao;
    use TratamentoErros;

    public function __construct(
        private VendaService $service,
        private CaixaService $caixaService,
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

            return view('venda::create', compact('atendentes', 'empresaId', 'clienteOld', 'clienteSelecionado', 'servicoOld', 'itensOld', 'formas', 'agendamento', 'limiteDesconto'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de venda');
        }
    }

    public function store(CriarVendaRequest $request): RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            // Resolve a empresa da venda: empresa_id explicito (sub-seletor futuro) >
            // contexto da listagem (filtro/unica empresa acessivel) > empresa padrao do
            // usuario. Sem o fallback, um usuario com varias empresas acessiveis e sem
            // contexto selecionado gerava agendamento/venda sem empresa_id (viola NOT NULL).
            // Cobrando um atendimento, a empresa e a dele: o titulo tem de nascer
            // na mesma unidade do agendamento, independente do contexto da tela.
            $agendamento = $request->agendamentoEmCobranca();

            $empresaId = match (true) {
                $agendamento !== null => (int) $agendamento->empresa_id,
                $request->filled('empresa_id') => (int) $request->empresa_id,
                default => ContextoEmpresa::resolver() ?? (int) $usuario->empresa_id,
            };

            return $this->comEmpresaDeCriacao($empresaId, fn () => $this->processarVenda($request, $empresaId));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao registrar venda');
        }
    }

    /**
     * Converte os dados do request, valida pre-requisitos (caixa aberto para
     * vendas a vista) e delega a criacao ao service conforme o tipo de venda:
     * produto, servico em etapas ou agendamento unico.
     */
    private function processarVenda(CriarVendaRequest $request, int $empresaId): RedirectResponse
    {
        $recebimentos = $this->extrairRecebimentos($request, $empresaId);

        // Sem toggle: a condição nasce das formas. Crediário (a loja financia o
        // cliente) → a prazo (carnê); qualquer combinação de formas imediatas
        // (dinheiro/pix/cartão) → à vista, com uma baixa por recebimento.
        $temCrediario = collect($recebimentos)->contains(fn (RecebimentoData $r) => $r->forma->tipo->forcaAPrazo());
        $condicao = $temCrediario ? CondicaoPagamento::APrazo : CondicaoPagamento::AVista;

        $formaRecebimentoPrazo = $request->forma_recebimento_prazo
            ? FormaRecebimentoPrazo::from($request->forma_recebimento_prazo)
            : null;

        $numeroParcelas = null;
        // A vista vence hoje, no calendario local (as 22h de Brasilia o now() ja e amanha).
        $primeiroVencimento = Carbon::parse(Relogio::hoje());
        if ($condicao->geraParcelas()) {
            $numeroParcelas = (int) $request->numero_parcelas;
            // Crediário respeita o teto de parcelas do cliente configurado na forma.
            $formaCrediario = $recebimentos[0]->forma;
            if ($formaCrediario->max_parcelas) {
                $numeroParcelas = min($numeroParcelas, $formaCrediario->max_parcelas);
            }
            $primeiroVencimento = Carbon::parse($request->primeiro_vencimento);
        }

        $mesReferencia = Carbon::parse($request->mes_referencia)->startOfMonth();

        // Parcelas editadas no preview só existem no fluxo a prazo (carnê).
        $parcelasPersonalizadas = $condicao->geraParcelas()
            ? $this->extrairParcelasPersonalizadas($request)
            : null;

        // Só a venda à-vista cujo dinheiro cai na gaveta (conta caixa) exige caixa
        // aberto. Basta UMA forma-gaveta (dinheiro) entre os recebimentos para exigir;
        // cartão e PIX que caem em banco/carteira não dependem de caixa.
        $exigeCaixa = $condicao === CondicaoPagamento::AVista
            && collect($recebimentos)->contains(fn (RecebimentoData $r) => $this->caixaService->exigeCaixaAberto($r->forma, $empresaId));
        if ($exigeCaixa && ! $this->caixaService->caixaAbertoDaEmpresa($empresaId, Relogio::hoje())) {
            return redirect()->back()->withInput()
                ->with('erro', 'É necessário abrir o caixa de hoje desta empresa para registrar vendas à vista.');
        }

        if ($request->tipo_venda === 'produto') {
            // So o validado: preco unitario, desconto e acrescimo do formulario nao passam daqui.
            $itens = (array) $request->validated('itens', []);

            // Form envia tudo como string ("cliente_id=422"); a assinatura do
            // service e ?int (strict_types). Casta preservando null (venda balcao).
            $clienteId = $request->filled('cliente_id') ? (int) $request->cliente_id : null;

            $this->service->criarVendaProduto(
                $clienteId,
                $itens,
                $condicao,
                $mesReferencia,
                $recebimentos,
                $numeroParcelas,
                $primeiroVencimento,
                $request->data,
                $request->observacao,
                $parcelasPersonalizadas,
                $formaRecebimentoPrazo,
            );

            return redirect()->route('vendas.index')->with('sucesso', 'Venda de produto registrada com sucesso.');
        }

        // Cobranca de atendimento existente: nao cria agendamento, so o titulo
        // (e finaliza). Precede o ramo de servico porque nao ha `servico_id` no
        // form — o servico vem do agendamento.
        if ($agendamento = $request->agendamentoEmCobranca()) {
            $this->authorize('update', $agendamento);

            $this->service->cobrarAtendimento(
                $agendamento,
                $condicao,
                $mesReferencia,
                $recebimentos,
                $numeroParcelas,
                $primeiroVencimento,
                $parcelasPersonalizadas,
                $formaRecebimentoPrazo,
            );

            return redirect()->route('agenda.index', ['data' => $agendamento->inicio->format('Y-m-d')])
                ->with('sucesso', 'Atendimento cobrado e finalizado.');
        }

        $servico = Servico::findOrFail($request->servico_id);

        // A venda respeita o expediente da unidade como a agenda respeita. Aqui
        // ainda nao ha o "agendar mesmo assim?" da agenda: quem tem autoridade
        // para encaixar passa direto (e o agendamento nasce marcado), quem nao
        // tem recebe a mesma recusa com a janela na mensagem.
        $encaixe = (bool) $request->user()->can('agendamento.forcar_horario');

        if ($servico->isEtapas()) {
            $this->service->criarEtapas(
                VenderEtapasData::from($request->validated()),
                $condicao,
                $mesReferencia,
                $recebimentos,
                $numeroParcelas,
                $primeiroVencimento,
                $parcelasPersonalizadas,
                $formaRecebimentoPrazo,
                $encaixe,
            );
            $msg = 'Serviço em etapas vendido com sucesso! Agendamentos criados.';
        } else {
            $payload = $request->validated();
            $payload['inicio'] = Carbon::createFromFormat('Y-m-d H:i', $payload['data'].' '.$payload['horario']);
            $valorCobrado = $request->validated('valor_cobrado');
            $this->service->criarUnico(
                AgendamentoData::from($payload),
                $condicao,
                $mesReferencia,
                $recebimentos,
                $numeroParcelas,
                $primeiroVencimento,
                $parcelasPersonalizadas,
                $formaRecebimentoPrazo,
                $encaixe,
                $valorCobrado === null ? null : (float) $valorCobrado,
            );
            $msg = 'Agendamento criado com sucesso.';
        }

        return redirect()->route('vendas.index')->with('sucesso', $msg);
    }

    /**
     * Resolve as linhas de recebimento do request em RecebimentoData, com a
     * forma (empresa-level) carregada e validada contra a empresa da venda.
     * O clamp de parcelas do cartão é por linha (só faz sentido em cartão
     * parcelável). A soma dos valores == total já foi validada no Request.
     *
     * @return array<int, RecebimentoData>
     */
    private function extrairRecebimentos(CriarVendaRequest $request, int $empresaId): array
    {
        return array_map(function (array $linha) use ($empresaId) {
            $forma = FormaPagamento::findOrFail((int) $linha['forma_pagamento_id']);

            // Defesa em profundidade: a forma tem de ser da MESMA empresa da venda
            // (um Admin multi-empresa não pode injetar forma de outra empresa numa baixa).
            abort_unless($forma->empresa_id === $empresaId, 422, 'Forma de pagamento inválida para esta empresa.');

            // `permite_parcelas` e o eixo correto de "esta forma parcela?". Antes a
            // guarda tambem exigia `gera_recebivel`, que pos-ADR-0011 so roteia a conta
            // destino — uma maquineta com destino na gaveta perderia o parcelamento.
            $parcelasCartao = $forma->permite_parcelas
                ? min(max(1, (int) ($linha['parcelas_cartao'] ?? 1)), $forma->max_parcelas ?? 1)
                : null;

            return new RecebimentoData(
                forma: $forma,
                valor: (float) $linha['valor'],
                parcelas_cartao: $parcelasCartao,
            );
        }, array_values($request->input('recebimentos', [])));
    }

    /**
     * Converte o array cru de parcelas editadas no preview em estrutura
     * consumível pelo CriarPagamentoComParcelasAction (datas como Carbon).
     * Retorna null se não há parcelas no request.
     */
    private function extrairParcelasPersonalizadas(CriarVendaRequest $request): ?array
    {
        $raw = $request->input('parcelas');
        if (empty($raw) || ! is_array($raw)) {
            return null;
        }

        return array_map(function (array $p) {
            return [
                'numero' => (int) $p['numero'],
                'total' => (int) $p['total'],
                'valor' => (float) $p['valor'],
                'data_vencimento' => Carbon::parse($p['data_vencimento']),
                'mes_referencia' => Carbon::parse($p['mes_referencia']),
            ];
        }, array_values($raw));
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
