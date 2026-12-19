<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Pagamento\Models\Pagamento as Modelo;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};

/** O titulo a receber (o modulo "Recebimentos"); a baixa e "o recebimento". */
final class Pagamento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a conta a receber';
    }

    public function campos(): array
    {
        return [
            'cliente_id' => 'o cliente',
            'agendamento_id' => 'o agendamento',
            'venda_etapas_id' => 'a venda em etapas',
            'venda_produto_id' => 'a venda',
            'valor_total' => 'o valor total',
            'desconto' => 'o desconto',
            'acrescimo' => 'o acréscimo',
            'condicao_pagamento' => 'a condição de pagamento',
            'forma_recebimento_prazo' => 'a forma de recebimento a prazo',
            'mes_referencia' => 'o mês de referência',
            'status' => 'a situação',
            'descricao' => 'a descrição',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor_total', 'desconto', 'acrescimo'];
    }

    public function referencias(): array
    {
        return [
            'cliente_id' => Cliente::class,
            'agendamento_id' => Agendamento::class,
            'venda_etapas_id' => VendaEtapas::class,
            'venda_produto_id' => VendaProduto::class,
        ];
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
        return ['cliente_id', 'valor_total'];
    }

    protected function verbosDeStatus(): array
    {
        return ['cancelado' => 'cancelou', 'estornado' => 'estornou'];
    }

    public function identificacao(Registro $registro): string
    {
        $cliente = $registro->texto('cliente_id');

        return $registro->numero().($cliente !== null ? " de {$cliente}" : '');
    }

    public function destaque(Registro $registro): ?string
    {
        return $registro->valor('valor_total') !== null ? Formatador::dinheiro($registro->valor('valor_total')) : null;
    }
}
