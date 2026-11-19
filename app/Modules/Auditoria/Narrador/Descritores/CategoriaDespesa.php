<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Despesa\Models\CategoriaDespesa as Modelo;

final class CategoriaDespesa extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a categoria de despesa';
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
