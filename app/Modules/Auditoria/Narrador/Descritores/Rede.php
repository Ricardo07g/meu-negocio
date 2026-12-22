<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Tenant\Models\Rede as Modelo;

final class Rede extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a rede';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'status' => 'a situação',
            'exigir_2fa' => 'a exigência de verificação em duas etapas',
            // Linhas antigas (antes do ADR-0038): o item "Confirmacao de identidade" tem linhas proprias.
            'exigir_2fa_exportar' => 'a exigência de verificação em duas etapas para exportar',
            'troca_senha_periodica' => 'a troca de senha periódica',
            'troca_senha_dias' => 'o período da troca de senha',
        ];
    }

    public function peso(): int
    {
        return 65;
    }
}
