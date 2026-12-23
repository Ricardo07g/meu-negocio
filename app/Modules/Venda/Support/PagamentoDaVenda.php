<?php

declare(strict_types=1);

namespace App\Modules\Venda\Support;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo};
use App\Modules\Venda\DTOs\RecebimentoData;
use Carbon\Carbon;

/** Como a venda sera paga, ja resolvido do formulario (formas carregadas, condicao derivada delas). */
final readonly class PagamentoDaVenda
{
    /**
     * @param  array<int, RecebimentoData>  $recebimentos
     * @param  array<int, array<string, mixed>>|null  $parcelasPersonalizadas  o carne editado no preview
     */
    public function __construct(
        public CondicaoPagamento $condicao,
        public array $recebimentos,
        public ?int $numeroParcelas = null,
        public ?Carbon $primeiroVencimento = null,
        public ?array $parcelasPersonalizadas = null,
        public ?FormaRecebimentoPrazo $formaRecebimentoPrazo = null,
    ) {}
}
