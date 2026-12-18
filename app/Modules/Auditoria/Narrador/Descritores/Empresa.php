<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Tenant\Models\{Empresa as Modelo, Plano};

final class Empresa extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a unidade';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'plano_id' => 'o plano',
            'trial_expira_em' => 'o fim do teste',
            'documento' => 'o documento',
            'telefone' => 'o telefone',
            'email' => 'o e-mail',
        ];
    }

    public function referencias(): array
    {
        return ['plano_id' => Plano::class];
    }

    public function peso(): int
    {
        return 60;
    }
}
