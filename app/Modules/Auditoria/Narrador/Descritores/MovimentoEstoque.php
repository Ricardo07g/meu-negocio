<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Estoque\Models\MovimentoEstoque as Modelo;
use App\Modules\Produto\Models\Produto;

final class MovimentoEstoque extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a movimentação de estoque';
    }

    public function campos(): array
    {
        return ['produto_id' => 'o produto', 'tipo' => 'o tipo', 'quantidade' => 'a quantidade'];
    }

    public function referencias(): array
    {
        return ['produto_id' => Produto::class];
    }

    public function traducoes(): array
    {
        return ['tipo' => ['entrada' => 'Entrada', 'saida' => 'Saída', 'ajuste' => 'Ajuste']];
    }

    public function peso(): int
    {
        return 10;
    }

    public function verboDaCriacao(): string
    {
        return 'registrou';
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['produto_id', 'tipo', 'quantidade'];
    }

    /** "registrou saída de 2 no estoque de 'Shampoo'"; o ajuste e o valor absoluto. */
    public function frase(string $evento, string $quem, Registro $registro, array $novos): ?string
    {
        if ($evento !== 'created') {
            return null;
        }

        $produto = $registro->texto('produto_id') ?? $registro->numero();
        $produto = str_starts_with($produto, '#') ? "do produto {$produto}" : "de '{$produto}'";
        $quantidade = $registro->valor('quantidade');
        $tipo = $registro->valor('tipo');
        $tipo = $tipo instanceof \BackedEnum ? $tipo->value : $tipo;

        return match ($tipo) {
            'ajuste' => "{$quem} ajustou o estoque {$produto} para {$quantidade}",
            'saida' => "{$quem} registrou saída de {$quantidade} no estoque {$produto}",
            default => "{$quem} registrou entrada de {$quantidade} no estoque {$produto}",
        };
    }
}
