<?php

declare(strict_types=1);

namespace App\Modules\Venda\Actions;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo, StatusVendaProduto};
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Actions\CriarPagamentoComParcelasAction;
use App\Modules\Pagamento\DTOs\CriarPagamentoData;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Produto\Models\Produto;
use App\Modules\Venda\Models\{VendaProduto, VendaProdutoItem};
use App\Support\Relogio;
use App\Support\Venda\{CalculoDoDesconto, QuemVende};
use Carbon\Carbon;

class CriarVendaProdutoAction
{
    public function __construct(
        private CriarPagamentoComParcelasAction $criarPagamento,
    ) {}

    /**
     * Cria a VendaProduto + itens (baixando estoque) + Pagamento com parcelas, pelo calculo do
     * desconto (tabela do cadastro x cobrado). A baixa a vista e feita posteriormente pelo
     * VendaService (precisa do CaixaService).
     *
     * @return array{venda: VendaProduto, pagamento: Pagamento}
     */
    public function executar(
        ?int $cliente_id,
        CalculoDoDesconto $calculo,
        CondicaoPagamento $condicao,
        Carbon $mesReferencia,
        ?FormaPagamento $formaAvista = null,
        ?int $numeroParcelas = null,
        ?Carbon $primeiroVencimento = null,
        ?string $data = null,
        ?string $observacao = null,
        ?array $parcelasPersonalizadas = null,
        ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
    ): array {
        // subtotal = tabela; o que se cobrou abaixo/acima dela fica em desconto/acrescimo.
        $venda = VendaProduto::create([
            'cliente_id' => $cliente_id ?: null,
            'usuario_id' => auth()->id(),
            'data' => $data ?? Relogio::hoje(),
            'subtotal' => $calculo->tabela(),
            'desconto' => $calculo->descontoBruto(),
            'acrescimo' => $calculo->acrescimoBruto(),
            'valor_total' => $calculo->cobrado(),
            'status' => StatusVendaProduto::Ativa,
            'observacao' => $observacao,
        ]);

        foreach ($calculo->linhasDeProduto() as $item) {
            VendaProdutoItem::create(['venda_produto_id' => $venda->id] + $item);

            Produto::find($item['produto_id'])->decrement('quantidade', $item['quantidade']);

            MovimentoEstoque::create([
                'produto_id' => $item['produto_id'],
                'tipo' => 'saida',
                'quantidade' => $item['quantidade'],
            ]);
        }

        $pagamento = $this->criarPagamento->executar(new CriarPagamentoData(
            valor_total: (float) $venda->valor_total,
            condicao_pagamento: $condicao,
            mes_referencia: $mesReferencia,
            cliente_id: $cliente_id,
            venda_produto_id: $venda->id,
            numero_parcelas: $numeroParcelas,
            primeiro_vencimento: $primeiroVencimento ?? Carbon::parse(Relogio::hoje()),
            forma_pagamento_avista: $formaAvista,
            forma_recebimento_prazo: $formaRecebimentoPrazo,
            parcelas_personalizadas: $parcelasPersonalizadas,
            valor_tabela: $calculo->tabela(),
            vendedor_id: QuemVende::id(),
            limite_desconto_vendedor: QuemVende::limite(),
        ));

        return ['venda' => $venda, 'pagamento' => $pagamento];
    }
}
