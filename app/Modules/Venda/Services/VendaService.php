<?php

declare(strict_types=1);

namespace App\Modules\Venda\Services;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo, StatusAgendamento, StatusPagamento, StatusParcela, StatusVendaEtapas, StatusVendaProduto};
use App\Exceptions\NegocioException;
use App\Modules\Agenda\Actions\{CancelarAgendamentoAction, CriarAgendamentoAction, FinalizarAgendamentoAction};
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Pagamento\Actions\CriarPagamentoComParcelasAction;
use App\Modules\Pagamento\DTOs\CriarPagamentoData;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Modules\Venda\Actions\{CriarVendaProdutoAction, VenderEtapasAction};
use App\Modules\Venda\DTOs\{AprovacaoInformada, RecebimentoData, VenderEtapasData};
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use App\Modules\Venda\Support\{AprovacaoLiberada, FotoDaVenda, PagamentoDaVenda};
use App\Support\{Busca, Relogio};
use App\Support\Venda\{CalculoDoDesconto, QuemVende};
use Carbon\{Carbon, CarbonImmutable};
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class VendaService
{
    /** O que o cartao e o detalhe leem do titulo, carregado junto: sem isto, seria uma consulta por venda. */
    private const DO_TITULO = [
        'pagamento.parcelas.baixas', 'pagamento.vendedor',
        'pagamento.aprovacaoDeDesconto.solicitante', 'pagamento.aprovacaoDeDesconto.aprovador',
    ];

    public function __construct(
        private CriarAgendamentoAction $criarAgendamento,
        private VenderEtapasAction $venderEtapas,
        private CancelarAgendamentoAction $cancelarAgendamento,
        private FinalizarAgendamentoAction $finalizarAgendamento,
        private CaixaService $caixaService,
        private CriarPagamentoComParcelasAction $criarPagamento,
        private CriarVendaProdutoAction $criarVendaProdutoAction,
        private AprovacoesDeDesconto $aprovacoes,
    ) {}

    public function listar(array $filtros = [], int $perPage = 20): LengthAwarePaginator
    {
        $tipo = $filtros['tipo'] ?? 'todos';
        [$dataInicio, $dataFim] = $this->resolverPeriodo($filtros);

        $etapas = collect();
        $unicos = collect();
        $produtos = collect();

        if ($tipo !== 'produto') {
            $etapasQuery = VendaEtapas::with(['cliente', 'servico', 'atendente', 'agendamentos.atendente', ...self::DO_TITULO])
                ->orderByDesc('created_at');
            $this->aplicarFiltrosComuns($etapasQuery, $filtros, $dataInicio, $dataFim, 'etapas');
            $this->aplicarBuscaEtapas($etapasQuery, $filtros['q'] ?? null);
            $this->aplicarStatusEtapas($etapasQuery, $filtros['status_venda'] ?? null);
            $etapas = $etapasQuery->get()->map(fn ($p) => $this->mapearEtapas($p));

            // Venda de servico unico E o agendamento que tem titulo. Agendamento
            // sem titulo e agenda, nao venda: sem o whereHas, todo agendamento
            // criado direto no calendario aparecia aqui com `valor = servico.valor`
            // (ver mapearUnico) sem ter gerado um centavo — receita fantasma na tela.
            $unicosQuery = Agendamento::with(['cliente', 'servico', 'atendente', ...self::DO_TITULO])
                ->whereNull('venda_etapas_id')
                ->whereHas('pagamento')
                ->orderByDesc('created_at');
            $this->aplicarFiltrosComuns($unicosQuery, $filtros, $dataInicio, $dataFim, 'unico');
            $this->aplicarBuscaUnico($unicosQuery, $filtros['q'] ?? null);
            $this->aplicarStatusUnico($unicosQuery, $filtros['status_venda'] ?? null);
            $this->aplicarValorUnico($unicosQuery, $filtros);
            $unicos = $unicosQuery->get()->map(fn ($a) => $this->mapearUnico($a));
        }

        if ($tipo !== 'servico') {
            $produtosQuery = VendaProduto::with(['cliente', 'usuario', 'itens.produto.arquivoPrincipal', ...self::DO_TITULO])
                ->orderByDesc('created_at');
            $this->aplicarFiltrosComuns($produtosQuery, $filtros, $dataInicio, $dataFim, 'produto');
            $this->aplicarBuscaProduto($produtosQuery, $filtros['q'] ?? null);
            $this->aplicarStatusProduto($produtosQuery, $filtros['status_venda'] ?? null);
            $produtos = $produtosQuery->get()->map(fn ($vp) => $this->mapearProduto($vp));
        }

        $vendas = collect($etapas)->merge($unicos)->merge($produtos)->sortByDesc('data')->values();

        $page = (int) (request()->query('page', 1));
        $slice = $vendas->forPage($page, $perPage)->values();

        return new LengthAwarePaginator(
            $slice,
            $vendas->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    /**
     * O periodo do filtro como intervalo semiaberto [inicio, fim) em UTC.
     *
     * Os dias sao do calendario LOCAL ("hoje" e o dia de quem vende), mas a listagem
     * filtra por `created_at`, que e instante gravado em UTC: as bordas viram meia-noite
     * local convertida. Sem isso, a venda das 22h de Brasilia caia no "hoje" de amanha.
     * Data digitada invalida e ignorada (o filtro some, a tela nao quebra).
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private function resolverPeriodo(array $filtros): array
    {
        $hoje = Relogio::agora();

        [$de, $ate] = match ($filtros['periodo_preset'] ?? null) {
            'hoje' => [$hoje, $hoje],
            'ontem' => [$hoje->subDay(), $hoje->subDay()],
            'esta_semana' => [$hoje->startOfWeek(), $hoje->endOfWeek()],
            'este_mes' => [$hoje->startOfMonth(), $hoje->endOfMonth()],
            'mes_passado' => [$hoje->subMonthNoOverflow()->startOfMonth(), $hoje->subMonthNoOverflow()->endOfMonth()],
            'ultimos_30_dias' => [$hoje->subDays(30), $hoje],
            'ultimos_90_dias' => [$hoje->subDays(90), $hoje],
            default => [null, null],
        };

        if (! empty($filtros['data_inicio'])) {
            $de = (string) $filtros['data_inicio'];
        }
        if (! empty($filtros['data_fim'])) {
            $ate = (string) $filtros['data_fim'];
        }

        $inicio = $de === null ? [] : $this->diaLocalEmUtc($de);
        $fim = $ate === null ? [] : $this->diaLocalEmUtc($ate);

        return [$inicio[0] ?? null, $fim[1] ?? null];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|array{}
     */
    private function diaLocalEmUtc(CarbonImmutable|string $dia): array
    {
        try {
            return Relogio::diaEmUtc($dia);
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    private function aplicarFiltrosComuns($query, array $filtros, ?CarbonImmutable $dataInicio, ?CarbonImmutable $dataFim, string $origem): void
    {
        if ($dataInicio) {
            $query->where('created_at', '>=', $dataInicio);
        }
        if ($dataFim) {
            $query->where('created_at', '<', $dataFim);
        }

        if (! empty($filtros['situacao_pagamento'])) {
            $situacao = $filtros['situacao_pagamento'];
            $hoje = Relogio::hoje();
            $query->whereHas('pagamento', function ($q) use ($situacao, $hoje) {
                match ($situacao) {
                    'pago' => $q->where('status', 'pago'),
                    'pendente' => $q->whereIn('status', ['pendente', 'parcial'])
                        ->whereHas('parcelas', fn ($p) => $p->where('status', StatusParcela::Pendente->value)
                            ->whereDate('data_vencimento', '>=', $hoje)),
                    'vencido' => $q->whereIn('status', ['pendente', 'parcial'])
                        ->whereHas('parcelas', fn ($p) => $p->where('status', StatusParcela::Pendente->value)
                            ->whereDate('data_vencimento', '<', $hoje)),
                    'estornado' => $q->where('status', 'estornado'),
                    default => null,
                };
            });
        }

        if (! empty($filtros['forma_pagamento'])) {
            $forma = $filtros['forma_pagamento'];
            $query->whereHas('pagamento', function ($q) use ($forma) {
                if ($forma === 'a_prazo') {
                    $q->where('condicao_pagamento', CondicaoPagamento::APrazo->value);
                } elseif ($forma === 'a_vista') {
                    $q->where('condicao_pagamento', CondicaoPagamento::AVista->value);
                } else {
                    $q->whereHas('parcelas', fn ($p) => $p->where('forma_pagamento_id', (int) $forma));
                }
            });
        }

        if (! empty($filtros['atendente_id'])) {
            $atendenteId = (int) $filtros['atendente_id'];
            if ($origem === 'produto') {
                $query->where('usuario_id', $atendenteId);
            } else {
                $query->where('atendente_id', $atendenteId);
            }
        }

        if ($origem !== 'unico') {
            if (! empty($filtros['valor_min'])) {
                $query->where('valor_total', '>=', (float) $filtros['valor_min']);
            }
            if (! empty($filtros['valor_max'])) {
                $query->where('valor_total', '<=', (float) $filtros['valor_max']);
            }
        }
    }

    private function aplicarValorUnico($query, array $filtros): void
    {
        // Valor da venda unica = o titulo (o cobrado), nao o preco do servico.
        if (! empty($filtros['valor_min'])) {
            $query->whereHas('pagamento', fn ($q) => $q->where('valor_total', '>=', (float) $filtros['valor_min']));
        }
        if (! empty($filtros['valor_max'])) {
            $query->whereHas('pagamento', fn ($q) => $q->where('valor_total', '<=', (float) $filtros['valor_max']));
        }
    }

    private function aplicarBuscaEtapas($query, ?string $q): void
    {
        if (! $q) {
            return;
        }
        $query->where(function ($sub) use ($q) {
            $sub->when(Busca::pareceId($q), fn ($porId) => $porId->where('id', $q))
                ->orWhereHas('cliente', fn ($r) => $r->whereLike('nome', Busca::termo($q)))
                ->orWhereHas('servico', fn ($r) => $r->whereLike('nome', Busca::termo($q)));
        });
    }

    private function aplicarBuscaUnico($query, ?string $q): void
    {
        if (! $q) {
            return;
        }
        $query->where(function ($sub) use ($q) {
            $sub->when(Busca::pareceId($q), fn ($porId) => $porId->where('id', $q))
                ->orWhereHas('cliente', fn ($r) => $r->whereLike('nome', Busca::termo($q)))
                ->orWhereHas('servico', fn ($r) => $r->whereLike('nome', Busca::termo($q)));
        });
    }

    private function aplicarBuscaProduto($query, ?string $q): void
    {
        if (! $q) {
            return;
        }
        $query->where(function ($sub) use ($q) {
            $sub->when(Busca::pareceId($q), fn ($porId) => $porId->where('id', $q))
                ->orWhereHas('cliente', fn ($r) => $r->whereLike('nome', Busca::termo($q)))
                ->orWhereHas('itens', fn ($r) => $r->whereLike('descricao', Busca::termo($q)));
        });
    }

    private function aplicarStatusEtapas($query, ?string $status): void
    {
        match ($status) {
            'em_andamento' => $query->where('status', 'ativo'),
            'concluido' => $query->where('status', 'concluido'),
            'cancelado' => $query->where('status', 'cancelado'),
            default => null,
        };
    }

    private function aplicarStatusUnico($query, ?string $status): void
    {
        match ($status) {
            'em_andamento' => $query->whereIn('status', ['agendado', 'confirmado']),
            'concluido' => $query->where('status', 'finalizado'),
            'cancelado' => $query->where('status', 'cancelado'),
            default => null,
        };
    }

    private function aplicarStatusProduto($query, ?string $status): void
    {
        match ($status) {
            'em_andamento' => $query->where('status', 'ativa'),
            'cancelado' => $query->where('status', 'cancelada'),
            'concluido' => $query->whereRaw('1 = 0'),
            default => null,
        };
    }

    private function mapearEtapas(VendaEtapas $p): object
    {
        return (object) [
            'tipo' => 'etapas',
            'id' => $p->id,
            'cliente' => $p->cliente->nome,
            'servico' => $p->servico->nome,
            'info' => $p->qtd_etapas.' sessões',
            'valor' => $p->valor_total,
            'status' => $p->status->value,
            'status_label' => $p->status->label(),
            'cor' => $p->status->cor(),
            // `created_at` e instante em UTC: a "data da venda" e o dia de quem vendeu.
            'data' => Relogio::local($p->created_at),
            'model' => $p,
        ];
    }

    private function mapearUnico(Agendamento $a): object
    {
        return (object) [
            'tipo' => 'unico',
            'id' => $a->id,
            'cliente' => $a->cliente->nome,
            'servico' => $a->servico->nome,
            'info' => $a->inicio->format('d/m/Y H:i'),
            // O que se cobrou (o titulo), nao o preco do cadastro: pode ter desconto.
            'valor' => $a->pagamento->valor_total ?? $a->servico->valor,
            'status' => $a->status->value,
            'status_label' => $a->status->label(),
            'cor' => $a->status->cor(),
            'data' => Relogio::local($a->created_at),
            'model' => $a,
        ];
    }

    private function mapearProduto(VendaProduto $vp): object
    {
        return (object) [
            'tipo' => 'produto',
            'id' => $vp->id,
            'cliente' => $vp->cliente->nome ?? '-',
            'servico' => $vp->itens->count().' produto(s)',
            'info' => $vp->itens->sum('quantidade').' un.',
            'valor' => $vp->valor_total,
            'status' => $vp->status->value,
            'status_label' => $vp->status->label(),
            'cor' => $vp->status->cor(),
            'data' => $vp->data ?? Relogio::local($vp->created_at),
            'model' => $vp,
        ];
    }

    /**
     * Carrega uma venda (por tipo) com as relações necessárias para a tela de
     * detalhes e devolve o mesmo objeto de linha usado na listagem.
     */
    public function detalhar(string $tipo, int $id): object
    {
        return match ($tipo) {
            'unico' => $this->mapearUnico(
                Agendamento::with(['cliente', 'servico', 'atendente', ...self::DO_TITULO])->findOrFail($id),
            ),
            'etapas' => $this->mapearEtapas(
                VendaEtapas::with(['cliente', 'servico', 'atendente', 'agendamentos.atendente', ...self::DO_TITULO])->findOrFail($id),
            ),
            'produto' => $this->mapearProduto(
                VendaProduto::with(['cliente', 'usuario', 'itens.produto.arquivoPrincipal', ...self::DO_TITULO])->findOrFail($id),
            ),
            default => abort(404, 'Tipo de venda inválido'),
        };
    }

    /**
     * Cria venda de serviço único + pagamento (título + parcelas).
     *
     * É a porta do pré-pago: vende primeiro, atende depois. O agendamento nasce
     * já com título. Quem atende primeiro e cobra no fim usa `cobrarAtendimento`.
     */
    public function criarUnico(
        AgendamentoData $data,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        array $recebimentos,
        ?int $numeroParcelas = null,
        ?Carbon $primeiroVencimento = null,
        ?array $parcelasPersonalizadas = null,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
        bool $forcarHorario = false,
        ?float $valorCobrado = null,
        ?AprovacaoInformada $aprovacao = null,
    ): Agendamento {
        $calculo = CalculoDoDesconto::deServicoUnico(Servico::findOrFail($data->servico_id), $valorCobrado);
        $pago = new PagamentoDaVenda($condicao, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo);
        $liberada = $this->liberarDesconto($calculo, $aprovacao, fn (int $empresaId): FotoDaVenda => FotoDaVenda::deServicoUnico($empresaId, $data, $calculo, $pago));

        return DB::transaction(function () use ($data, $condicao, $mesReferencia, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo, $forcarHorario, $calculo, $liberada) {
            $this->gastarAprovacao($liberada);
            $agendamento = $this->criarAgendamento->executar($data, $forcarHorario);

            $pagamento = $this->criarTituloDoAgendamento(
                $agendamento, $calculo, $condicao, $mesReferencia, $recebimentos,
                $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo,
            );
            $this->vincularAprovacao($liberada, $pagamento);

            $this->baixarAVistaSeAplicavel($pagamento, $condicao, $recebimentos);

            return $agendamento;
        });
    }

    /**
     * Cobra um atendimento que já existe na agenda e o finaliza.
     *
     * É a ponte que faltava entre agenda e financeiro: o agendamento criado
     * direto no calendário nasce sem título, e sem este caminho o atendimento
     * acontecia, era finalizado e nunca virava receita. Cobrar e finalizar são
     * o mesmo ato do balcão, então acontecem na mesma transação.
     *
     * @param  array<int, RecebimentoData>  $recebimentos
     * @param  array<int, array<string, mixed>>|null  $parcelasPersonalizadas
     */
    public function cobrarAtendimento(
        Agendamento $agendamento,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        array $recebimentos,
        ?int $numeroParcelas = null,
        ?Carbon $primeiroVencimento = null,
        ?array $parcelasPersonalizadas = null,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
    ): Agendamento {
        return DB::transaction(function () use ($agendamento, $condicao, $mesReferencia, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo) {
            if ($agendamento->foiCobrado()) {
                throw new NegocioException('Este atendimento já tem uma cobrança registrada.');
            }

            // Cobranca do atendimento e sempre pelo preco do cadastro: sem desconto aqui
            // (spec 2026-12-22, fora de escopo — vira o projeto "agenda nasce da venda").
            $calculo = CalculoDoDesconto::deServicoUnico(Servico::findOrFail($agendamento->servico_id), null);

            $pagamento = $this->criarTituloDoAgendamento(
                $agendamento, $calculo, $condicao, $mesReferencia, $recebimentos,
                $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo,
            );

            $this->baixarAVistaSeAplicavel($pagamento, $condicao, $recebimentos);

            // Já finalizado (cobrança tardia de um atendimento encerrado sem
            // desfecho) não regride nem estoura: o título é o que faltava.
            if ($agendamento->status !== StatusAgendamento::Finalizado) {
                $this->finalizarAgendamento->executar($agendamento);
            }

            return $agendamento->fresh();
        });
    }

    /**
     * Passo financeiro de um agendamento: o título (+ parcelas) que o transforma
     * em venda. O valor vem sempre do `CalculoDoDesconto` (ADR-0039): no pré-pago,
     * o cobrado do formulário (a tabela fica em `valor_tabela`); na cobrança no fim
     * do atendimento, o preço do cadastro. Para ler o valor de um atendimento
     * vendido, use o título (`pagamento.valor_total`), nunca `servico.valor`.
     *
     * @param  array<int, RecebimentoData>  $recebimentos
     * @param  array<int, array<string, mixed>>|null  $parcelasPersonalizadas
     */
    private function criarTituloDoAgendamento(
        Agendamento $agendamento,
        CalculoDoDesconto $calculo,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        array $recebimentos,
        ?int $numeroParcelas,
        ?Carbon $primeiroVencimento,
        ?array $parcelasPersonalizadas,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo,
    ): Pagamento {
        return $this->criarPagamento->executar(new CriarPagamentoData(
            valor_total: $calculo->cobrado(),
            condicao_pagamento: $condicao,
            mes_referencia: $mesReferencia,
            cliente_id: $agendamento->cliente_id,
            agendamento_id: $agendamento->id,
            numero_parcelas: $numeroParcelas,
            primeiro_vencimento: $primeiroVencimento ?? Carbon::parse(Relogio::hoje()),
            forma_pagamento_avista: $recebimentos[0]->forma,
            forma_recebimento_prazo: $formaRecebimentoPrazo,
            parcelas_personalizadas: $parcelasPersonalizadas,
            valor_tabela: $calculo->tabela(),
            vendedor_id: QuemVende::id(),
            limite_desconto_vendedor: QuemVende::limite(),
        ));
    }

    /**
     * Cria venda de serviço em etapas + pagamento.
     */
    public function criarEtapas(
        VenderEtapasData $data,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        array $recebimentos,
        ?int $numeroParcelas = null,
        ?Carbon $primeiroVencimento = null,
        ?array $parcelasPersonalizadas = null,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
        bool $forcarHorario = false,
        ?AprovacaoInformada $aprovacao = null,
    ): VendaEtapas {
        $calculo = CalculoDoDesconto::deEtapas(Servico::findOrFail($data->servico_id), count($data->datas), (float) $data->valor_total);
        $pago = new PagamentoDaVenda($condicao, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo);
        $liberada = $this->liberarDesconto($calculo, $aprovacao, fn (int $empresaId): FotoDaVenda => FotoDaVenda::deEtapas($empresaId, $data, $calculo, $pago));

        return DB::transaction(function () use ($data, $condicao, $mesReferencia, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo, $forcarHorario, $calculo, $liberada) {
            $this->gastarAprovacao($liberada);
            $etapas = $this->venderEtapas->executar($data, $forcarHorario, $calculo);

            $pagamento = $this->criarPagamento->executar(new CriarPagamentoData(
                valor_total: $calculo->cobrado(),
                condicao_pagamento: $condicao,
                mes_referencia: $mesReferencia,
                cliente_id: $data->cliente_id,
                venda_etapas_id: $etapas->id,
                numero_parcelas: $numeroParcelas,
                primeiro_vencimento: $primeiroVencimento ?? Carbon::parse(Relogio::hoje()),
                forma_pagamento_avista: $recebimentos[0]->forma,
                forma_recebimento_prazo: $formaRecebimentoPrazo,
                parcelas_personalizadas: $parcelasPersonalizadas,
                valor_tabela: $calculo->tabela(),
                vendedor_id: QuemVende::id(),
                limite_desconto_vendedor: QuemVende::limite(),
            ));
            $this->vincularAprovacao($liberada, $pagamento);

            $this->baixarAVistaSeAplicavel($pagamento, $condicao, $recebimentos);

            return $etapas;
        });
    }

    public function criarVendaProduto(
        ?int $cliente_id,
        array $itens,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        array $recebimentos,
        ?int $numeroParcelas = null,
        ?Carbon $primeiroVencimento = null,
        ?string $data = null,
        ?string $observacao = null,
        ?array $parcelasPersonalizadas = null,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
        ?AprovacaoInformada $aprovacao = null,
    ): VendaProduto {
        $calculo = CalculoDoDesconto::deProdutos($itens);
        $pago = new PagamentoDaVenda($condicao, $recebimentos, $numeroParcelas, $primeiroVencimento, $parcelasPersonalizadas, $formaRecebimentoPrazo);
        $liberada = $this->liberarDesconto($calculo, $aprovacao, fn (int $empresaId): FotoDaVenda => FotoDaVenda::deProdutos($empresaId, $cliente_id, $calculo, $pago, $data));

        return DB::transaction(function () use ($cliente_id, $calculo, $condicao, $mesReferencia, $recebimentos, $numeroParcelas, $primeiroVencimento, $data, $observacao, $parcelasPersonalizadas, $formaRecebimentoPrazo, $liberada) {
            $this->gastarAprovacao($liberada);

            ['venda' => $venda, 'pagamento' => $pagamento] = $this->criarVendaProdutoAction->executar(
                cliente_id: $cliente_id,
                calculo: $calculo,
                condicao: $condicao,
                mesReferencia: $mesReferencia,
                formaAvista: $recebimentos[0]->forma,
                numeroParcelas: $numeroParcelas,
                primeiroVencimento: $primeiroVencimento,
                data: $data,
                observacao: $observacao,
                parcelasPersonalizadas: $parcelasPersonalizadas,
                formaRecebimentoPrazo: $formaRecebimentoPrazo,
            );
            $this->vincularAprovacao($liberada, $pagamento);

            $this->baixarAVistaSeAplicavel($pagamento, $condicao, $recebimentos);

            return $venda;
        });
    }

    /**
     * O desconto da venda cabe no limite de quem esta vendendo (spec 2026-12-22, secao 9)? Conferido
     * antes de gravar qualquer coisa: acima do limite, so com a aprovacao desta mesma venda (ADR-0040),
     * senao nada nasce (agendamento, estoque, titulo). Dentro do limite, a aprovacao informada so conta
     * se for desta venda: ela se encerra junto. Sem usuario logado (seeder, comando) nao ha limite.
     *
     * @param  \Closure(int): FotoDaVenda  $foto  recebe a unidade da venda
     * @return AprovacaoLiberada|null a que esta venda gasta (ou encerra) ao gravar
     *
     * @throws NegocioException
     */
    private function liberarDesconto(CalculoDoDesconto $calculo, ?AprovacaoInformada $aprovacao, \Closure $foto): ?AprovacaoLiberada
    {
        $limite = QuemVende::limite();
        $vendedor = QuemVende::pessoa();

        if ($vendedor === null) {
            return null;
        }

        if ($aprovacao === null) {
            $calculo->exigirDentroDoLimite($limite);

            return null;
        }

        return $calculo->excede($limite)
            ? $this->aprovacoes->conferir($aprovacao, $foto($aprovacao->empresaId), $vendedor)
            : $this->aprovacoes->dentroDoLimite($aprovacao, $foto($aprovacao->empresaId), $vendedor);
    }

    private function gastarAprovacao(?AprovacaoLiberada $liberada): void
    {
        if ($liberada !== null) {
            $liberada->gasta ? $this->aprovacoes->usar($liberada->pedido) : $this->aprovacoes->dispensar($liberada->pedido);
        }
    }

    private function vincularAprovacao(?AprovacaoLiberada $liberada, Pagamento $titulo): void
    {
        if ($liberada?->gasta) {
            $this->aprovacoes->vincular($liberada->pedido, $titulo);
        }
    }

    /**
     * Se for venda à vista, aplica as baixas na parcela única — uma por
     * recebimento (split de formas: parte pix, parte dinheiro, parte cartão).
     * A soma dos recebimentos já foi validada == total da venda; cada baixa é
     * roteada pela sua forma (dinheiro exige caixa aberto e gera lançamento;
     * cartão/pix só registram a baixa). A prazo (crediário) não baixa aqui.
     *
     * @param  array<int, RecebimentoData>  $recebimentos
     */
    private function baixarAVistaSeAplicavel(Pagamento $pagamento, CondicaoPagamento $condicao, array $recebimentos): void
    {
        if ($condicao !== CondicaoPagamento::AVista) {
            return;
        }

        $parcela = $pagamento->parcelas->first();
        if (! $parcela) {
            return;
        }

        foreach ($recebimentos as $recebimento) {
            $this->caixaService->darBaixaParcelaPagamento(
                $parcela,
                $recebimento->valor,
                $recebimento->forma,
                parcelasCartao: $recebimento->parcelas_cartao,
            );
            // saldoRestante() fresco para a próxima linha (a última cai no restante).
            $parcela->refresh();
        }
    }

    /**
     * Cancela a venda de serviço único — o que significa duas coisas diferentes
     * conforme o atendimento já tenha acontecido ou não.
     *
     * **Ainda não atendido**: cancelar a venda é cancelar o compromisso — some da
     * agenda e o dinheiro volta.
     *
     * **Já finalizado**: o serviço foi prestado; desfazer isso seria mentir sobre
     * o passado. Cancelar aqui é *estornar a cobrança* — o agendamento continua
     * Finalizado e passa a exibir situação "Estornado". Sem esta distinção, toda
     * cobrança feita na finalização ficaria sem caminho de volta, porque a Action
     * (com razão) recusa cancelar um atendimento realizado.
     */
    public function cancelarUnico(Agendamento $agendamento): Agendamento
    {
        return DB::transaction(function () use ($agendamento) {
            if ($agendamento->status === StatusAgendamento::Finalizado) {
                $this->estornarPagamentoSeExistir($agendamento->pagamento);

                return $agendamento->fresh();
            }

            // O estorno mora na Action: cancelar pela agenda e cancelar pela tela
            // de vendas são o mesmo evento, e ter os dois caminhos estornando
            // geraria contra-lançamento em dobro (estorno não é idempotente).
            $this->cancelarAgendamento->executar($agendamento);

            return $agendamento->fresh();
        });
    }

    public function cancelarEtapas(VendaEtapas $etapas): VendaEtapas
    {
        return DB::transaction(function () use ($etapas) {
            $etapas->agendamentos()
                ->whereIn('status', ['agendado', 'confirmado'])
                ->update(['status' => 'cancelado']);

            $etapas->update(['status' => StatusVendaEtapas::Cancelado]);

            $this->estornarPagamentoSeExistir($etapas->pagamento);

            return $etapas->fresh();
        });
    }

    public function cancelarVendaProduto(VendaProduto $venda): VendaProduto
    {
        return DB::transaction(function () use ($venda) {
            $venda->load('itens');

            foreach ($venda->itens as $item) {
                Produto::find($item->produto_id)?->increment('quantidade', $item->quantidade);

                MovimentoEstoque::create([
                    'produto_id' => $item->produto_id,
                    'tipo' => 'entrada',
                    'quantidade' => $item->quantidade,
                ]);
            }

            $venda->update(['status' => StatusVendaProduto::Cancelada]);

            $this->estornarPagamentoSeExistir($venda->pagamento);

            return $venda->fresh();
        });
    }

    private function estornarPagamentoSeExistir(?Pagamento $pagamento): void
    {
        if (! $pagamento) {
            return;
        }

        // Estorno não é idempotente: cada passagem gera contra-lançamento por
        // baixa. Título já desfeito não volta a ser desfeito.
        if (in_array($pagamento->status, [StatusPagamento::Estornado, StatusPagamento::Cancelado], true)) {
            return;
        }

        $this->caixaService->estornarPagamento($pagamento);
    }

    /**
     * Remove uma venda de serviço único: desfaz os lançamentos (mesmo estorno
     * do cancelamento) e aplica soft delete no agendamento e no pagamento.
     * Se já estiver cancelada, apenas o soft delete é aplicado.
     */
    public function removerUnico(Agendamento $agendamento): void
    {
        DB::transaction(function () use ($agendamento) {
            if ($agendamento->status->value !== 'cancelado') {
                $this->cancelarUnico($agendamento);
                $agendamento->refresh();
            }

            $agendamento->pagamento?->delete();
            $agendamento->delete();
        });
    }

    /**
     * Remove uma venda em etapas: estorna (se ainda ativa) e aplica soft delete
     * na venda, no pagamento e nos agendamentos das sessões.
     */
    public function removerEtapas(VendaEtapas $etapas): void
    {
        DB::transaction(function () use ($etapas) {
            if ($etapas->status !== StatusVendaEtapas::Cancelado) {
                $this->cancelarEtapas($etapas);
                $etapas->refresh();
            }

            $etapas->agendamentos()->get()->each->delete();
            $etapas->pagamento?->delete();
            $etapas->delete();
        });
    }

    /**
     * Remove uma venda de produto: devolve estoque e estorna (se ainda ativa) e
     * aplica soft delete na venda e no pagamento.
     */
    public function removerVendaProduto(VendaProduto $venda): void
    {
        DB::transaction(function () use ($venda) {
            if ($venda->status !== StatusVendaProduto::Cancelada) {
                $this->cancelarVendaProduto($venda);
                $venda->refresh();
            }

            $venda->pagamento?->delete();
            $venda->delete();
        });
    }
}
