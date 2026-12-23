<?php

declare(strict_types=1);

namespace App\Modules\Venda\Requests;

use App\Enums\FormaRecebimentoPrazo;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Servico\Models\Servico;
use App\Support\Agenda\RegrasDeVinculo;
use App\Support\{ContextoEmpresa, Relogio};
use App\Support\Parcelamento\CalculadoraParcelas;
use App\Support\Venda\CalculoDoDesconto;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CriarVendaRequest extends FormRequest
{
    /** O maior valor que as colunas de dinheiro guardam (`decimal(10,2)`). */
    private const VALOR_MAX = 99999999.99;

    private const QUANTIDADE_MAX = 100000;

    public function authorize(): bool
    {
        return $this->user()->can('agendamento.criar');
    }

    public function rules(): array
    {
        $tipoVenda = $this->input('tipo_venda', 'servico');

        // ME-010 v3: empresa vem do contexto da listagem (URL `?empresa_id=X`)
        // ou do header (`empresas_atuais`). Form NAO precisa enviar; se enviar,
        // validamos contra `empresas_atuais` para defesa em profundidade.
        $empresasAtuais = $this->empresasAtuais();
        $regrasEmpresa = [
            'empresa_id' => array_filter([
                'nullable',
                'integer',
                $empresasAtuais !== [] ? 'in:'.implode(',', $empresasAtuais) : null,
            ]),
            // Aprovacao do desconto acima do limite (ADR-0040). De quem e, para qual venda e se ainda
            // vale, quem confere e o AprovacoesDeDesconto.
            'aprovacao_id' => ['nullable', 'integer', 'min:1'],
        ];

        // Forma e empresa-level: aceita so formas de rede + empresa acessivel.
        // O gate preciso (forma pertence a empresa da venda) e o findOrFail +
        // abort_unless do LeitorDaVenda (recebimentos).
        $formaAcessivel = Rule::exists('formas_pagamento', 'id')
            ->whereNull('deleted_at')
            ->where('rede_id', $this->user()->rede_id);
        if ($empresasAtuais !== []) {
            $formaAcessivel->whereIn('empresa_id', $empresasAtuais);
        }

        // Recebimentos: N linhas (forma + valor). A soma == total e a
        // obrigatoriedade dos campos de crediario sao checadas em withValidator().
        $pagamentoRules = [
            'mes_referencia' => ['required', 'date'],
            'recebimentos' => ['required', 'array', 'min:1'],
            'recebimentos.*.forma_pagamento_id' => ['required', 'integer', $formaAcessivel],
            'recebimentos.*.valor' => ['required', 'numeric', 'min:0.01', 'max:'.self::VALOR_MAX],
            'recebimentos.*.parcelas_cartao' => ['nullable', 'integer', 'min:1', 'max:'.CalculadoraParcelas::MAX_PARCELAS],
            // Campos do carne (crediario): required condicional em withValidator().
            'numero_parcelas' => ['nullable', 'integer', 'min:2', 'max:'.CalculadoraParcelas::MAX_PARCELAS],
            // `today` da validacao e o do app (UTC): as 21h de Brasilia ja seria amanha e o
            // vencimento para hoje seria recusado. O piso e o dia local.
            'primeiro_vencimento' => ['nullable', 'date', 'after_or_equal:'.Relogio::hoje()],
            'forma_recebimento_prazo' => ['nullable', Rule::enum(FormaRecebimentoPrazo::class)],
            'parcelas' => ['nullable', 'array'],
            'parcelas.*.numero' => ['required_with:parcelas', 'integer', 'min:1'],
            'parcelas.*.total' => ['required_with:parcelas', 'integer', 'min:1'],
            'parcelas.*.valor' => ['required_with:parcelas', 'numeric', 'min:0.01'],
            'parcelas.*.data_vencimento' => ['required_with:parcelas', 'date'],
            'parcelas.*.mes_referencia' => ['required_with:parcelas', 'date'],
        ];

        if ($tipoVenda === 'produto') {
            return array_merge($regrasEmpresa, [
                'tipo_venda' => ['required', 'in:servico,produto'],
                // `exists` monta query propria e ignora o global scope de rede.
                'cliente_id' => ['nullable', 'integer', $this->daRede('clientes')],
                'itens' => ['required', 'array', 'min:1'],
                'itens.*.produto_id' => ['required', 'integer', $this->daRede('produtos')],
                'itens.*.quantidade' => ['required', 'integer', 'min:1', 'max:'.self::QUANTIDADE_MAX],
                // So o que o cliente paga por unidade. Preco de tabela, desconto e acrescimo saem
                // do cadastro no servidor (CalculoDoDesconto): o formulario nao os informa.
                'itens.*.valor_cobrado' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::VALOR_MAX],
                'data' => ['nullable', 'date'],
                'observacao' => ['nullable', 'string'],
            ], $pagamentoRules);
        }

        // Cobranca de atendimento ja agendado: cliente, servico, atendente e
        // horario vem do agendamento, nao do form. So o bloco financeiro e
        // preenchido — por isso os vinculos deixam de ser obrigatorios aqui.
        $agendamento = $this->agendamentoEmCobranca();
        $servico = $agendamento->servico ?? Servico::find($this->input('servico_id'));
        $isEtapas = ! $agendamento && $servico && $servico->isEtapas();

        $rules = [
            'tipo_venda' => ['required', 'in:servico,produto'],
            'agendamento_id' => [
                'nullable',
                'integer',
                Rule::exists('agendamentos', 'id')
                    ->whereNull('deleted_at')
                    ->where('rede_id', $this->user()->rede_id),
            ],
        ] + RegrasDeVinculo::paraAgendamento(
            (int) $this->user()->rede_id,
            // A unidade da venda, nao a do filtro da listagem.
            $this->empresaDaVenda() ?: null,
            $agendamento === null,
            $agendamento ? (int) $agendamento->atendente_id : null,
        );

        if ($agendamento) {
            return array_merge($regrasEmpresa, $rules, $pagamentoRules);
        }

        if ($isEtapas) {
            $rules += [
                'valor_total' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:'.self::VALOR_MAX],
                'horario' => ['required', 'date_format:H:i'],
                // Lista: o horario de cada sessao e achado pela posicao dela.
                'datas' => ['required', 'array', 'list', 'min:1'],
                'datas.*' => ['required', 'date_format:Y-m-d'],
                'horarios' => ['nullable', 'array', 'list'],
                'horarios.*' => ['nullable', 'date_format:H:i'],
            ];
        } else {
            $rules += [
                'data' => ['required', 'date_format:Y-m-d'],
                'horario' => ['required', 'date_format:H:i'],
                // Sem valor, vende pelo preco do cadastro.
                'valor_cobrado' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:'.self::VALOR_MAX],
            ];
        }

        return array_merge($regrasEmpresa, $rules, $pagamentoRules);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'primeiro_vencimento.after_or_equal' => 'O primeiro vencimento não pode ser antes de hoje.',
        ];
    }

    /**
     * Validacoes cruzadas dos recebimentos (data-driven, ja que nao ha mais
     * toggle a-vista/a-prazo): a soma bate com o total; crediario e single-line
     * e exige os dados do carne.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $linhas = $this->input('recebimentos');
            if (! is_array($linhas) || $linhas === []) {
                return;
            }

            // 1) Soma dos recebimentos deve bater com o total da venda.
            $total = $this->totalDaVenda();
            if ($total !== null) {
                $soma = array_sum(array_map(fn ($l) => (float) ($l['valor'] ?? 0), $linhas));
                if (abs($soma - $total) > 0.01) {
                    $v->errors()->add(
                        'recebimentos',
                        sprintf(
                            'A soma dos recebimentos (R$ %s) nao bate com o total da venda (R$ %s).',
                            number_format($soma, 2, ',', '.'),
                            number_format($total, 2, ',', '.'),
                        ),
                    );
                }
            }

            // 2) Resolve as formas escopadas (rede + empresas acessiveis) para
            // saber quais forcam "a prazo" (crediario).
            $ids = array_filter(array_map(fn ($l) => (int) ($l['forma_pagamento_id'] ?? 0), $linhas));
            $formas = FormaPagamento::withoutGlobalScope('empresa')
                ->where('rede_id', $this->user()->rede_id)
                ->when($this->empresasAtuais() !== [], fn ($q) => $q->whereIn('empresa_id', $this->empresasAtuais()))
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');

            $temCrediario = collect($linhas)->contains(
                fn ($l) => $formas->get((int) ($l['forma_pagamento_id'] ?? 0))?->tipo->forcaAPrazo() === true,
            );

            // 3) Crediario (a loja financia o cliente) nao combina com outras
            // formas na mesma venda (v1: split imediato e crediario sao modos distintos).
            if ($temCrediario && count($linhas) > 1) {
                $v->errors()->add(
                    'recebimentos',
                    'Crediario nao pode ser combinado com outras formas de recebimento na mesma venda.',
                );
            }

            // 4) Crediario exige os dados do carne.
            if ($temCrediario) {
                if (! $this->filled('numero_parcelas')) {
                    $v->errors()->add('numero_parcelas', 'Informe o numero de parcelas do crediario.');
                }
                if (! $this->filled('primeiro_vencimento')) {
                    $v->errors()->add('primeiro_vencimento', 'Informe o primeiro vencimento do crediario.');
                }
                if (! $this->filled('forma_recebimento_prazo')) {
                    $v->errors()->add('forma_recebimento_prazo', 'Informe a forma de recebimento do crediario.');
                }
            }
        });
    }

    /** Catalogo (cliente/produto) e rede-level: o vinculo tem de ser da mesma rede. */
    private function daRede(string $tabela): mixed
    {
        return Rule::exists($tabela, 'id')
            ->whereNull('deleted_at')
            ->where('rede_id', $this->user()->rede_id);
    }

    /**
     * Universo de empresas acessiveis (para escopar a validacao da forma).
     *
     * @return array<int, int>
     */
    private function empresasAtuais(): array
    {
        return (array) session('empresas_atuais', []);
    }

    /**
     * Agendamento sendo cobrado, quando a venda parte de um atendimento que ja
     * existe na agenda. Resolvido pelo model (global scopes de rede/empresa),
     * nunca por query crua — e o que impede cobrar atendimento de outro tenant.
     */
    public function agendamentoEmCobranca(): ?Agendamento
    {
        if (! $this->filled('agendamento_id')) {
            return null;
        }

        return Agendamento::with('servico')->find((int) $this->input('agendamento_id'));
    }

    /**
     * A unidade em que a venda nasce, igual ao gravar e ao pedir aprovacao de desconto. Cobrando um
     * atendimento, a dele (o titulo nasce na mesma unidade do agendamento, independente da tela);
     * senao: empresa_id explicito > contexto da listagem (filtro/unica acessivel) > a padrao do
     * usuario. Sem o fallback, quem tem varias empresas e nenhuma em contexto gravava sem
     * empresa_id (viola NOT NULL).
     */
    public function empresaDaVenda(): int
    {
        if ($agendamento = $this->agendamentoEmCobranca()) {
            return (int) $agendamento->empresa_id;
        }

        return $this->filled('empresa_id')
            ? (int) $this->input('empresa_id')
            : (ContextoEmpresa::resolver() ?? (int) $this->user()->empresa_id);
    }

    /**
     * Total da venda conforme o tipo, para comparar com a soma dos recebimentos.
     * Retorna null quando ainda nao da para calcular (ex.: servico inexistente).
     */
    private function totalDaVenda(): ?float
    {
        if ($this->input('tipo_venda', 'servico') === 'produto') {
            // Produto inexistente (ou de outra rede) ja tem erro proprio no campo.
            try {
                return CalculoDoDesconto::deProdutos((array) $this->input('itens', []))->cobrado();
            } catch (ModelNotFoundException) {
                return null;
            }
        }

        // Cobrando atendimento: o valor e o do servico agendado, nunca o que o
        // form mandar. Ler do request aqui abriria a porta para cobrar R$ 0,01
        // por um servico de R$ 200 so trocando o `servico_id` no POST.
        $agendamento = $this->agendamentoEmCobranca();
        if ($agendamento) {
            return (float) $agendamento->servico->valor;
        }

        $servico = Servico::find($this->input('servico_id'));
        if (! $servico) {
            return null;
        }

        if ($servico->isEtapas()) {
            return $this->filled('valor_total') ? (float) $this->input('valor_total') : null;
        }

        return $this->filled('valor_cobrado') && is_numeric($this->input('valor_cobrado'))
            ? (float) $this->input('valor_cobrado')
            : (float) $servico->valor;
    }
}
