<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Produto\Models\CategoriaProduto as Modelo;

final class CategoriaProduto extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a categoria de produto';
    }

    public function campoNome(): string
    {
        return 'descricao';
    }

    public function campos(): array
    {
        return ['descricao' => 'a descrição', 'ativo' => 'ativa'];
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
