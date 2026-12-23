<?php

declare(strict_types=1);

namespace App\Support\Venda;

use App\Exceptions\NegocioException;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Support\Percentual;

/**
 * A conta do desconto de uma venda (spec 2026-12-22, secao 7) — fonte unica para o Request
 * (soma dos recebimentos), o controller (limite de quem vende) e as Actions (o que gravar).
 *
 * O preco de tabela sai SEMPRE do cadastro (produto ou servico), nunca do formulario: baixar o
 * preco unitario e dar desconto, e ve-se aqui. Tudo em centavos inteiros ate a exibicao, para
 * 500 / 3 sessoes nao sobrar centavo. O desconto da venda e LIQUIDO sobre o total ("sempre total
 * da venda"): acrescimo numa linha compensa desconto noutra.
 */
final class CalculoDoDesconto
{
    /**
     * @param  list<array<string, mixed>>  $linhas  por linha: `tabela` e `cobrado` em centavos (+ dados do produto)
     */
    private function __construct(private readonly array $linhas) {}

    /**
     * @param  array<int, array<string, mixed>>  $linhas  por linha: `tabela` e `cobrado` em centavos
     */
    public static function deLinhasEmCentavos(array $linhas): self
    {
        return new self(array_values($linhas));
    }

    /**
     * Carrinho de produtos: `$itens[] = ['produto_id', 'quantidade', 'valor_cobrado']` (cobrado
     * unitario). O preco de tabela vem do cadastro, pelo escopo da rede de quem esta logado;
     * qualquer outra chave do item (preco unitario, desconto, acrescimo) e ignorada.
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    public static function deProdutos(array $itens): self
    {
        $linhas = [];

        foreach (array_values($itens) as $item) {
            $produto = Produto::findOrFail((int) ($item['produto_id'] ?? 0));
            $quantidade = max(0, (int) ($item['quantidade'] ?? 0));
            $tabelaUnitario = self::centavos((float) $produto->valor_venda);
            // Sem cobrado informado (chamada interna), vale a tabela: nunca desconto por omissao.
            $cobradoUnitario = isset($item['valor_cobrado']) && is_numeric($item['valor_cobrado'])
                ? self::centavos((float) $item['valor_cobrado'])
                : $tabelaUnitario;

            $linhas[] = [
                'tabela' => $tabelaUnitario * $quantidade,
                'cobrado' => $cobradoUnitario * $quantidade,
                'produto_id' => $produto->id,
                'descricao' => (string) $produto->nome,
                'quantidade' => $quantidade,
                'tabela_unitario' => $tabelaUnitario,
            ];
        }

        return new self($linhas);
    }

    /** Servico unico (pre-pago ou cobranca): tabela = `servico.valor`; sem cobrado, vale a tabela. */
    public static function deServicoUnico(Servico $servico, ?float $cobrado): self
    {
        $tabela = self::centavos((float) $servico->valor);

        return new self([[
            'tabela' => $tabela,
            'cobrado' => $cobrado === null ? $tabela : self::centavos($cobrado),
        ]]);
    }

    /**
     * Servico em etapas: o preco do cadastro vale para as sessoes do cadastro; vendendo outra
     * quantidade, a tabela acompanha na proporcao. Sem `qtd_etapas` valido (dado antigo), o
     * pacote e de preco fechado.
     */
    public static function deEtapas(Servico $servico, int $sessoes, float $cobrado): self
    {
        $valorDoPacote = self::centavos((float) $servico->valor);
        $sessoesDoPacote = (int) ($servico->qtd_etapas ?? 0);

        $tabela = $sessoesDoPacote >= 1 && $sessoes >= 1
            ? (int) round($valorDoPacote * $sessoes / $sessoesDoPacote)
            : $valorDoPacote;

        return new self([['tabela' => $tabela, 'cobrado' => self::centavos($cobrado)]]);
    }

    public function tabela(): float
    {
        return self::reais($this->tabelaEmCentavos());
    }

    public function cobrado(): float
    {
        return self::reais($this->cobradoEmCentavos());
    }

    /** Desconto da venda: liquido, sobre o total. */
    public function desconto(): float
    {
        return self::reais($this->descontoEmCentavos());
    }

    /** Soma dos descontos de cada linha (o que a linha cobrou abaixo da tabela). */
    public function descontoBruto(): float
    {
        return self::reais(array_sum(array_map(fn (array $l): int => max(0, (int) $l['tabela'] - (int) $l['cobrado']), $this->linhas)));
    }

    /** Soma dos acrescimos de cada linha (o que a linha cobrou acima da tabela). */
    public function acrescimoBruto(): float
    {
        return self::reais(array_sum(array_map(fn (array $l): int => max(0, (int) $l['cobrado'] - (int) $l['tabela']), $this->linhas)));
    }

    /** Desconto da venda em % da tabela, com 2 casas. */
    public function percentual(): float
    {
        $tabela = $this->tabelaEmCentavos();

        return $tabela > 0 ? round($this->descontoEmCentavos() * 100 / $tabela, 2) : 0.0;
    }

    /**
     * O desconto passa do limite (%)? `null` = sem limite. Conta exata em inteiros: 5,00% com
     * limite de 5% cabe; 5,01% nao.
     */
    public function excede(?float $limite): bool
    {
        if ($limite === null) {
            return false;
        }

        $limiteEmCentesimos = (int) round($limite * 100);

        return $this->descontoEmCentavos() * 10_000 > $limiteEmCentesimos * $this->tabelaEmCentavos();
    }

    /**
     * Recusa a venda cujo desconto passa do limite de quem vende. Na etapa 1 nao ha pedido de
     * aprovacao: a saida e ajustar os valores ou um administrador registrar a venda.
     *
     * @throws NegocioException
     */
    public function exigirDentroDoLimite(?float $limite): void
    {
        if (! $this->excede($limite)) {
            return;
        }

        $saida = 'Ajuste os valores ou peça a um administrador para registrar a venda.';

        if ((float) $limite <= 0) {
            throw new NegocioException("Seu perfil não permite dar desconto. {$saida}");
        }

        // Percentual no formato da tela ("8,7%", "5%") e os reais junto: 5,001% arredonda para
        // "5%", e so os reais mostram por que passou.
        throw new NegocioException(sprintf(
            'O desconto desta venda é de %s (%s) e passa do seu limite de %s (até %s). %s',
            self::reaisEmTexto($this->descontoEmCentavos()),
            Percentual::texto($this->percentual()),
            Percentual::texto((float) $limite),
            self::reaisEmTexto($this->maximoDeDescontoEmCentavos((float) $limite)),
            $saida,
        ));
    }

    /** O maior desconto que cabe no limite (%), em centavos: a mesma conta exata do `excede`. */
    public function maximoDeDescontoEmCentavos(float $limite): int
    {
        return intdiv((int) round($limite * 100) * $this->tabelaEmCentavos(), 10_000);
    }

    private static function reaisEmTexto(int $centavos): string
    {
        return 'R$ '.number_format($centavos / 100, 2, ',', '.');
    }

    /**
     * Linhas de produto prontas para `venda_produto_itens`: `valor_unitario` e a tabela
     * unitaria (o que o cadastro dizia na hora), `desconto`/`acrescimo` da linha e `subtotal`
     * = o cobrado da linha.
     *
     * @return list<array{produto_id: int, descricao: string, quantidade: int, valor_unitario: float, desconto: float, acrescimo: float, subtotal: float}>
     */
    public function linhasDeProduto(): array
    {
        return array_map(fn (array $l): array => [
            'produto_id' => (int) $l['produto_id'],
            'descricao' => (string) $l['descricao'],
            'quantidade' => (int) $l['quantidade'],
            'valor_unitario' => self::reais((int) $l['tabela_unitario']),
            'desconto' => self::reais(max(0, (int) $l['tabela'] - (int) $l['cobrado'])),
            'acrescimo' => self::reais(max(0, (int) $l['cobrado'] - (int) $l['tabela'])),
            'subtotal' => self::reais((int) $l['cobrado']),
        ], array_values(array_filter($this->linhas, fn (array $l): bool => isset($l['produto_id']))));
    }

    /**
     * As linhas cruas do calculo, em centavos: `tabela` e `cobrado` da linha e, no carrinho,
     * `produto_id`, `descricao` e `quantidade`. E o que a foto da venda guarda (ADR-0040).
     *
     * @return list<array<string, mixed>>
     */
    public function linhasEmCentavos(): array
    {
        return $this->linhas;
    }

    private function tabelaEmCentavos(): int
    {
        return (int) array_sum(array_column($this->linhas, 'tabela'));
    }

    private function cobradoEmCentavos(): int
    {
        return (int) array_sum(array_column($this->linhas, 'cobrado'));
    }

    private function descontoEmCentavos(): int
    {
        return max(0, $this->tabelaEmCentavos() - $this->cobradoEmCentavos());
    }

    private static function centavos(float $reais): int
    {
        return (int) round($reais * 100);
    }

    private static function reais(int $centavos): float
    {
        return round($centavos / 100, 2);
    }
}
