<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Tenant\Models\Plano as Modelo;

/** Catalogo do sistema (Gratis/Pro), sem rede: citado pela licenca da unidade. */
final class Plano extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o plano';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function global(): bool
    {
        return true;
    }
}
