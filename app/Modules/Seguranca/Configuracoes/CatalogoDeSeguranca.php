<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/** Lista ordenada dos itens e a conta da nota. Nao conhece nenhum item em particular. */
final class CatalogoDeSeguranca
{
    /** @param list<ItemDeSeguranca> $itens */
    public function __construct(private readonly array $itens) {}

    /** @return list<ItemDeSeguranca> */
    public function itens(): array
    {
        return $this->itens;
    }

    public function item(string $chave): ?ItemDeSeguranca
    {
        foreach ($this->itens as $item) {
            if ($item->chave() === $chave) {
                return $item;
            }
        }

        return null;
    }

    /** round(100 x pesos ativos / pesos de todos os itens): item novo nao quebra a escala. */
    public function nota(Rede $rede): int
    {
        $total = array_sum(array_map(fn (ItemDeSeguranca $i): int => $i->peso(), $this->itens));

        if ($total === 0) {
            return 0;
        }

        $ativos = array_sum(array_map(
            fn (ItemDeSeguranca $i): int => $i->ativo($rede) ? $i->peso() : 0,
            $this->itens,
        ));

        return (int) round(100 * $ativos / $total);
    }

    /** @return list<ItemDeSeguranca> inativos, maior peso primeiro; item opcional nao "falta" (ADR-0037) */
    public function faltam(Rede $rede): array
    {
        $inativos = array_values(array_filter(
            $this->itens,
            fn (ItemDeSeguranca $i): bool => ! $i instanceof ItemOpcional && ! $i->ativo($rede),
        ));

        usort($inativos, fn (ItemDeSeguranca $a, ItemDeSeguranca $b): int => $b->peso() <=> $a->peso());

        return $inativos;
    }
}
