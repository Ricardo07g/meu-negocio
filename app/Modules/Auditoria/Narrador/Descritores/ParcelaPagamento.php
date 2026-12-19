<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Models\{Pagamento, ParcelaPagamento as Modelo};

final class ParcelaPagamento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a parcela';
    }

    public function campos(): array
    {
        return [
            'numero' => 'o número',
            'total' => 'o total de parcelas',
            'valor' => 'o valor',
            'valor_pago' => 'o valor pago',
            'data_vencimento' => 'o vencimento',
            'mes_referencia' => 'o mês de referência',
            'forma_pagamento_id' => 'a forma de pagamento',
            'status' => 'a situação',
            'observacao' => 'a observação',
            'pagamento_id' => 'a conta a receber',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor', 'valor_pago'];
    }

    public function referencias(): array
    {
        return ['pagamento_id' => Pagamento::class, 'forma_pagamento_id' => FormaPagamento::class];
    }

    /** O nome da forma ja vem da referencia; a copia gravada na parcela e redundante. */
    public function ocultos(): array
    {
        return ['forma_pagamento_nome'];
    }

    public function peso(): int
    {
        return 30;
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['numero', 'total', 'pagamento_id', 'valor'];
    }

    protected function verbosDeStatus(): array
    {
        return ['cancelado' => 'cancelou', 'renegociado' => 'renegociou'];
    }

    /** "2/3 da conta a receber #45". */
    public function identificacao(Registro $registro): string
    {
        $numero = $registro->valor('numero');
        $total = $registro->valor('total');
        $titulo = $registro->texto('pagamento_id');
        $titulo = $titulo !== null && ! str_starts_with($titulo, '#') ? "'{$titulo}'" : $titulo;

        return ($numero !== null ? "{$numero}/{$total}" : $registro->numero())
            .($titulo !== null ? ' da conta a receber '.$titulo : '');
    }

    public function destaque(Registro $registro): ?string
    {
        return $registro->valor('valor') !== null ? Formatador::dinheiro($registro->valor('valor')) : null;
    }
}
