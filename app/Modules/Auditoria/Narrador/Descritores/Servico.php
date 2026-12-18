<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Servico\Models\Servico as Modelo;

final class Servico extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o serviço';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'valor' => 'o preço',
            'duracao' => 'a duração (min)',
            'tipo' => 'o tipo',
            'qtd_etapas' => 'a quantidade de etapas',
            'descricao' => 'a descrição',
        ];
    }

    public function dinheiro(): array
    {
        return ['valor'];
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
