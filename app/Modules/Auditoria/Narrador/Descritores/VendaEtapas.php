<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaEtapas as Modelo;

final class VendaEtapas extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a venda em etapas';
    }

    public function campos(): array
    {
        return [
            'cliente_id' => 'o cliente',
            'servico_id' => 'o serviço',
            'atendente_id' => 'o atendente',
            'data' => 'a data',
            'valor_total' => 'o valor total',
            'desconto' => 'o desconto',
            'acrescimo' => 'o acréscimo',
            'qtd_etapas' => 'a quantidade de etapas',
            'status' => 'a situação',
            'observacao' => 'a observação',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor_total', 'desconto', 'acrescimo'];
    }

    public function referencias(): array
    {
        return ['cliente_id' => Cliente::class, 'servico_id' => Servico::class, 'atendente_id' => Usuario::class];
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
        return ['cancelado' => 'cancelou', 'concluido' => 'concluiu'];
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
