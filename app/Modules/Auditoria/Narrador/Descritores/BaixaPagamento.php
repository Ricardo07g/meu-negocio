<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Caixa\Models\{BaixaPagamento as Modelo, Caixa};
use App\Modules\Conta\Models\Conta;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Models\ParcelaPagamento;

final class BaixaPagamento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o recebimento';
    }

    public function campos(): array
    {
        return [
            'valor' => 'o valor',
            'multa' => 'a multa',
            'juros' => 'os juros',
            'desconto' => 'o desconto',
            'forma_pagamento_id' => 'a forma de pagamento',
            'parcelas_cartao' => 'as parcelas no cartão',
            'estornado_em' => 'estornado em',
            'data' => 'a data',
            'conta_id' => 'a conta',
            'caixa_id' => 'o caixa',
            'parcela_pagamento_id' => 'a parcela',
            'observacao' => 'a observação',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor', 'multa', 'juros', 'desconto'];
    }

    public function referencias(): array
    {
        return [
            'forma_pagamento_id' => FormaPagamento::class,
            'conta_id' => Conta::class,
            'caixa_id' => Caixa::class,
            'parcela_pagamento_id' => ParcelaPagamento::class,
        ];
    }

    public function ocultos(): array
    {
        return ['forma_pagamento_nome'];
    }

    public function peso(): int
    {
        return 20;
    }

    public function verboDaCriacao(): string
    {
        return 'registrou';
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['valor', 'forma_pagamento_nome'];
    }

    public function verboDaAlteracao(array $novos): ?string
    {
        if (($novos['estornado_em'] ?? null) !== null) {
            return 'estornou';
        }

        return parent::verboDaAlteracao($novos);
    }

    /** "de R$ 100,00 (Pix)". */
    public function identificacao(Registro $registro): string
    {
        $valor = $registro->texto('valor');
        $forma = $registro->valor('forma_pagamento_nome');

        return $valor === null ? $registro->numero() : "de {$valor}".(is_string($forma) && $forma !== '' ? " ({$forma})" : '');
    }
}
