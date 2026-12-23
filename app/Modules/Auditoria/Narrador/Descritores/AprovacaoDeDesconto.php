<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto as Modelo;

/** O pedido so tem registros manuais (FrasesManuais); aqui fica como ele e citado. */
final class AprovacaoDeDesconto extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o pedido de desconto';
    }

    public function campos(): array
    {
        return ['solicitante_id' => 'quem pediu'];
    }

    public function referencias(): array
    {
        return ['solicitante_id' => Usuario::class];
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['solicitante_id'];
    }

    /** "#12 de Ana". */
    public function identificacao(Registro $registro): string
    {
        $quem = $registro->texto('solicitante_id');

        return $registro->numero().($quem !== null ? " de {$quem}" : '');
    }
}
