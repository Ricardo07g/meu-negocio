<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaProduto as Modelo;

final class VendaProduto extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a venda';
    }

    public function campos(): array
    {
        return [
            'cliente_id' => 'o cliente',
            'usuario_id' => 'o vendedor',
            'data' => 'a data',
            'subtotal' => 'o subtotal',
            'desconto' => 'o desconto',
            'acrescimo' => 'o acréscimo',
            'valor_total' => 'o valor total',
            'status' => 'a situação',
            'observacao' => 'a observação',
        ];
    }

    public function dinheiro(): array
    {
        return ['subtotal', 'desconto', 'acrescimo', 'valor_total'];
    }

    public function referencias(): array
    {
        return ['cliente_id' => Cliente::class, 'usuario_id' => Usuario::class];
    }

    public function peso(): int
    {
        return 100;
    }

    public function verboDaCriacao(): string
    {
        return 'registrou';
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['cliente_id', 'valor_total'];
    }

    protected function verbosDeStatus(): array
    {
        return ['cancelada' => 'cancelou'];
    }

    /** "#123 de Ana". */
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
