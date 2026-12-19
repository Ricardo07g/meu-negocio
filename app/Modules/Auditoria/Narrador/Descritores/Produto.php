<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Produto\Models\{CategoriaProduto, Produto as Modelo};

final class Produto extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o produto';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'codigo' => 'o código',
            'codigo_barras' => 'o código de barras',
            'descricao' => 'a descrição',
            'categoria_produto_id' => 'a categoria',
            'quantidade' => 'a quantidade em estoque',
            'valor_custo' => 'o custo',
            'valor_venda' => 'o preço de venda',
            'estoque_minimo' => 'o estoque mínimo',
            'unidade' => 'a unidade de medida',
            'ativo' => 'ativo',
            'observacoes' => 'as observações',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor_custo', 'valor_venda'];
    }

    public function referencias(): array
    {
        return ['categoria_produto_id' => CategoriaProduto::class];
    }

    public function peso(): int
    {
        return 50;
    }

    public function verboDaCriacao(): string
    {
        return 'cadastrou';
    }
}
