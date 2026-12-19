<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\FormaPagamento\Models\{FormaPagamento, FormaPagamentoTaxa as Modelo};

final class FormaPagamentoTaxa extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a taxa';
    }

    public function campos(): array
    {
        return [
            'forma_pagamento_id' => 'a forma de pagamento',
            'parcela_min' => 'a parcela inicial',
            'parcela_max' => 'a parcela final',
            'taxa_percentual' => 'o percentual',
        ];
    }

    public function percentuais(): array
    {
        return ['taxa_percentual'];
    }

    public function referencias(): array
    {
        return ['forma_pagamento_id' => FormaPagamento::class];
    }

    public function peso(): int
    {
        return 10;
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['forma_pagamento_id', 'parcela_min', 'parcela_max'];
    }

    /** "de 2 a 6x da forma 'Crédito'". */
    public function identificacao(Registro $registro): string
    {
        $forma = $registro->texto('forma_pagamento_id');
        $min = $registro->valor('parcela_min');
        $max = $registro->valor('parcela_max');

        return ($min !== null ? "de {$min} a {$max}x" : $registro->numero())
            .($forma !== null ? " da forma '{$forma}'" : '');
    }
}
