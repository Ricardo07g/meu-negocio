<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Conta\Models\{Conta, Exportacao as Modelo};

/** So registros manuais (log `exportacoes`): a frase vem das FrasesManuais. */
final class Exportacao extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a exportação do extrato';
    }

    public function campos(): array
    {
        return [
            'conta_id' => 'a conta',
            'formato' => 'o formato',
            'periodo_inicio' => 'o início do período',
            'periodo_fim' => 'o fim do período',
            'status' => 'a situação',
        ];
    }

    public function referencias(): array
    {
        return ['conta_id' => Conta::class];
    }

    public function peso(): int
    {
        return 40;
    }
}
