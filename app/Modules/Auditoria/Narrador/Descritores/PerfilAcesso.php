<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\PerfilAcesso\Models\PerfilAcesso as Modelo;

/** So registros manuais (criou/alterou/excluiu, com as permissoes): frase das FrasesManuais. */
final class PerfilAcesso extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o perfil de acesso';
    }

    public function campoNome(): string
    {
        return 'name';
    }

    public function campos(): array
    {
        return ['name' => 'o nome'];
    }

    public function ocultos(): array
    {
        return ['guard_name'];
    }

    public function peso(): int
    {
        return 60;
    }
}
