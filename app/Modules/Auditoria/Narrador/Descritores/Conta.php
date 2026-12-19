<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Conta\Models\Conta as Modelo;

/** Nao e auditada; so citada (destino da forma, conta do caixa, extrato exportado). */
final class Conta extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a conta';
    }

    public function campoNome(): string
    {
        return 'nome';
    }
}
