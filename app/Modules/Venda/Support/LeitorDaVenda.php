<?php

declare(strict_types=1);

namespace App\Modules\Venda\Support;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo};
use App\Exceptions\NegocioException;
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Servico\Models\Servico;
use App\Modules\Venda\DTOs\{RecebimentoData, VenderEtapasData};
use App\Modules\Venda\Requests\CriarVendaRequest;
use App\Support\Relogio;
use Carbon\Carbon;

/**
 * Le o formulario de venda (ja validado) e devolve a venda pronta para gravar ou para fotografar
 * no pedido de aprovacao. E o unico lugar que interpreta o request: condicao, carne, parcelas do
 * cartao e tipo da venda saem daqui iguais nos dois caminhos.
 */
class LeitorDaVenda
{
    public function __construct(private CaixaService $caixaService) {}

    public function ler(CriarVendaRequest $request, int $empresaId): VendaLida
    {
        $pagamento = $this->pagamento($request, $empresaId);
        $mesReferencia = Carbon::parse($request->mes_referencia)->startOfMonth();

        if ($request->tipo_venda === 'produto') {
            return new VendaLida(
                VendaLida::PRODUTO, $empresaId, $pagamento, $mesReferencia,
                // Form envia tudo como string ("cliente_id=422"); a assinatura do
                // service e ?int (strict_types). Casta preservando null (venda balcao).
                clienteId: $request->filled('cliente_id') ? (int) $request->cliente_id : null,
                // So o validado: preco unitario, desconto e acrescimo do formulario nao passam daqui.
                itens: (array) $request->validated('itens', []),
                data: $request->data,
                observacao: $request->observacao,
            );
        }

        // Cobranca de atendimento existente: precede o servico porque nao ha `servico_id` no
        // form — o servico vem do agendamento.
        if ($agendamento = $request->agendamentoEmCobranca()) {
            return new VendaLida(VendaLida::COBRANCA, $empresaId, $pagamento, $mesReferencia, emCobranca: $agendamento);
        }

        $servico = Servico::findOrFail($request->servico_id);

        if ($servico->isEtapas()) {
            $etapas = VenderEtapasData::from($request->validated());

            return new VendaLida(
                VendaLida::ETAPAS, $empresaId, $pagamento, $mesReferencia,
                clienteId: $etapas->cliente_id, servico: $servico, etapas: $etapas,
            );
        }

        $payload = $request->validated();
        $payload['inicio'] = Carbon::createFromFormat('Y-m-d H:i', $payload['data'].' '.$payload['horario']);
        $agendamento = AgendamentoData::from($payload);
        $valorCobrado = $request->validated('valor_cobrado');

        return new VendaLida(
            VendaLida::UNICO, $empresaId, $pagamento, $mesReferencia,
            clienteId: $agendamento->cliente_id, servico: $servico, agendamento: $agendamento,
            valorCobrado: $valorCobrado === null ? null : (float) $valorCobrado,
        );
    }

    /**
     * So a venda a vista cujo dinheiro cai na gaveta (conta caixa) exige caixa aberto. Basta UMA
     * forma-gaveta (dinheiro) entre os recebimentos; cartao e PIX que caem em banco ou carteira nao
     * dependem de caixa.
     *
     * @throws NegocioException
     */
    public function exigirCaixaAberto(VendaLida $venda): void
    {
        $exigeCaixa = $venda->pagamento->condicao === CondicaoPagamento::AVista
            && collect($venda->pagamento->recebimentos)
                ->contains(fn (RecebimentoData $r) => $this->caixaService->exigeCaixaAberto($r->forma, $venda->empresaId));

        if ($exigeCaixa && ! $this->caixaService->caixaAbertoDaEmpresa($venda->empresaId, Relogio::hoje())) {
            throw new NegocioException('É necessário abrir o caixa de hoje desta empresa para registrar vendas à vista.');
        }
    }

    private function pagamento(CriarVendaRequest $request, int $empresaId): PagamentoDaVenda
    {
        $recebimentos = $this->recebimentos($request, $empresaId);

        // Sem toggle: a condição nasce das formas. Crediário (a loja financia o
        // cliente) → a prazo (carnê); qualquer combinação de formas imediatas
        // (dinheiro/pix/cartão) → à vista, com uma baixa por recebimento.
        $temCrediario = collect($recebimentos)->contains(fn (RecebimentoData $r) => $r->forma->tipo->forcaAPrazo());
        $condicao = $temCrediario ? CondicaoPagamento::APrazo : CondicaoPagamento::AVista;

        $formaRecebimentoPrazo = $request->forma_recebimento_prazo
            ? FormaRecebimentoPrazo::from($request->forma_recebimento_prazo)
            : null;

        if (! $condicao->geraParcelas()) {
            return new PagamentoDaVenda(
                $condicao, $recebimentos,
                // A vista vence hoje, no calendario local (as 22h de Brasilia o now() ja e amanha).
                primeiroVencimento: Carbon::parse(Relogio::hoje()),
                formaRecebimentoPrazo: $formaRecebimentoPrazo,
            );
        }

        $numeroParcelas = (int) $request->numero_parcelas;
        // Crediário respeita o teto de parcelas do cliente configurado na forma.
        $formaCrediario = $recebimentos[0]->forma;
        if ($formaCrediario->max_parcelas) {
            $numeroParcelas = min($numeroParcelas, $formaCrediario->max_parcelas);
        }

        return new PagamentoDaVenda(
            $condicao, $recebimentos, $numeroParcelas, Carbon::parse($request->primeiro_vencimento),
            // Parcelas editadas no preview só existem no fluxo a prazo (carnê).
            $this->parcelasPersonalizadas($request), $formaRecebimentoPrazo,
        );
    }

    /**
     * Resolve as linhas de recebimento do request em RecebimentoData, com a
     * forma (empresa-level) carregada e validada contra a empresa da venda.
     * O clamp de parcelas do cartão é por linha (só faz sentido em cartão
     * parcelável). A soma dos valores == total já foi validada no Request.
     *
     * @return array<int, RecebimentoData>
     */
    private function recebimentos(CriarVendaRequest $request, int $empresaId): array
    {
        return array_map(function (array $linha) use ($empresaId) {
            // Sem o escopo de unidade: ele segue o filtro da listagem, que pode estar em outra. Quem
            // decide e a linha de baixo: a forma tem de ser da MESMA empresa da venda (um Admin
            // multi-empresa não pode injetar forma de outra empresa numa baixa).
            $forma = FormaPagamento::withoutGlobalScope('empresa')->findOrFail((int) $linha['forma_pagamento_id']);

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
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function parcelasPersonalizadas(CriarVendaRequest $request): ?array
    {
        $raw = $request->input('parcelas');
        if (empty($raw) || ! is_array($raw)) {
            return null;
        }

        return array_map(fn (array $p): array => [
            'numero' => (int) $p['numero'],
            'total' => (int) $p['total'],
            'valor' => (float) $p['valor'],
            'data_vencimento' => Carbon::parse($p['data_vencimento']),
            'mes_referencia' => Carbon::parse($p['mes_referencia']),
        ], array_values($raw));
    }
}
