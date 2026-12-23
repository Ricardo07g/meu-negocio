<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador as Modelo;
use App\Modules\Usuario\Models\Usuario;

/** O pedido de computador so tem registros manuais (FrasesManuais); aqui fica como ele e citado. */
final class AutorizacaoDeComputador extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o pedido de computador';
    }

    public function campos(): array
    {
        return ['usuario_id' => 'de quem é'];
    }

    public function referencias(): array
    {
        return ['usuario_id' => Usuario::class];
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['usuario_id'];
    }

    /** "#12 de Ana". */
    public function identificacao(Registro $registro): string
    {
        $quem = $registro->texto('usuario_id');

        return $registro->numero().($quem !== null ? " de {$quem}" : '');
    }
}
