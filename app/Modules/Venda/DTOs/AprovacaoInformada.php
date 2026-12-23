<?php

declare(strict_types=1);

namespace App\Modules\Venda\DTOs;

/** A aprovacao de desconto que o formulario diz ter, e a unidade em que a venda vai nascer. So um palpite: o servidor confere tudo. */
final readonly class AprovacaoInformada
{
    public function __construct(
        public int $id,
        public int $empresaId,
    ) {}
}
