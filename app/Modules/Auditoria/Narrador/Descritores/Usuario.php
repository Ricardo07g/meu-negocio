<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Usuario\Models\Usuario as Modelo;

final class Usuario extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o usuário';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'email' => 'o e-mail',
            'ativo' => 'ativo',
            'atende' => 'atende clientes',
            'email_verified_at' => 'e-mail confirmado em',
        ];
    }

    public function peso(): int
    {
        return 60;
    }

    public function verboDaCriacao(): string
    {
        return 'cadastrou';
    }
}
