<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\Despesa\Models\{CategoriaDespesa, Despesa as Modelo};

final class Despesa extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a despesa';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'categoria_despesa_id' => 'a categoria',
            'fornecedor_nome' => 'o fornecedor',
            'documento' => 'o documento',
            'valor_total' => 'o valor total',
            'condicao_pagamento' => 'a condição de pagamento',
            'forma_recebimento_prazo' => 'a forma de pagamento a prazo',
            'mes_referencia' => 'o mês de referência',
            'data_emissao' => 'a data de emissão',
            'status' => 'a situação',
            'observacoes' => 'as observações',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor_total'];
    }

    public function referencias(): array
    {
        return ['categoria_despesa_id' => CategoriaDespesa::class];
    }

    public function peso(): int
    {
        return 80;
    }

    public function verboDaCriacao(): string
    {
        return 'lançou';
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['valor_total'];
    }

    protected function verbosDeStatus(): array
    {
        return ['cancelada' => 'cancelou'];
    }

    public function destaque(Registro $registro): ?string
    {
        return $registro->valor('valor_total') !== null ? Formatador::dinheiro($registro->valor('valor_total')) : null;
    }
}
