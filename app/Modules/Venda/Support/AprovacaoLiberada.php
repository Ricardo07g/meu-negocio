<?php

declare(strict_types=1);

namespace App\Modules\Venda\Support;

use App\Modules\Venda\Models\AprovacaoDeDesconto;

/**
 * A aprovacao desta venda e o que fazer com ela ao gravar: gastar (a venda e a aprovada) ou so
 * encerrar (o preco do cadastro caiu e a venda passou a caber no limite sem ela).
 */
final readonly class AprovacaoLiberada
{
    public function __construct(
        public AprovacaoDeDesconto $pedido,
        public bool $gasta = true,
    ) {}
}
