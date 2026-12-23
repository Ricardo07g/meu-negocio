<?php

declare(strict_types=1);

namespace App\Support\Menu;

/**
 * A barra azul do celular: os atalhos do trabalho do dia (Inicio, Agenda, Vendas, Caixa), tirados do
 * menu da pessoa pela rota. Nao repete regra de permissao nem de licenca: o que o menu nao tem, a
 * barra tambem nao tem. O "Menu" (abre a gaveta) e da tela, sempre no fim.
 */
final class BarraDoCelular
{
    /** Rotas dos atalhos, na ordem da barra. */
    private const ROTAS = ['dashboard', 'agenda.index', 'vendas.index', 'caixas.index'];

    /**
     * @param  list<SecaoDoMenu>  $secoes  a saida de MenuLateral::para()
     * @return list<ItemDoMenu>
     */
    public static function para(array $secoes): array
    {
        $porRota = [];
        foreach ($secoes as $secao) {
            foreach ($secao->itens as $item) {
                if ($item->rota !== null) {
                    $porRota[$item->rota] ??= $item;
                }
            }
        }

        $itens = [];
        foreach (self::ROTAS as $rota) {
            if (isset($porRota[$rota])) {
                $itens[] = $porRota[$rota];
            }
        }

        return $itens;
    }
}
