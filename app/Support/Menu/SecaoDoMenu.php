<?php

declare(strict_types=1);

namespace App\Support\Menu;

/**
 * Um grupo do menu lateral, com um titulo curto em caixa alta. Sem titulo, os itens ficam soltos no
 * topo (o "Inicio").
 *
 * Uma secao `recolhida` (o "Ajustes") vira um botao que abre ali mesmo: os itens se separam pelos
 * `bloco` deles, e o botao mostra a soma dos contadores de dentro, para nada que pede acao sumir
 * dentro de um grupo fechado.
 */
final readonly class SecaoDoMenu
{
    /**
     * @param  string  $chave  identificador estavel (`data-menu-secao`), usado nos testes
     * @param  list<ItemDoMenu>  $itens
     */
    public function __construct(
        public string $chave,
        public ?string $titulo,
        public array $itens,
        public bool $recolhida = false,
    ) {}

    /** Soma dos contadores dos itens (e dos filhos deles). */
    public function contador(): int
    {
        $total = 0;
        foreach ($this->itens as $item) {
            $total += $item->contador;
            foreach ($item->filhos as $filho) {
                $total += $filho->contador;
            }
        }

        return $total;
    }

    /** A tela atual e de algum item desta secao? (Recolhida, ela ja nasce aberta.) */
    public function aberta(): bool
    {
        foreach ($this->itens as $item) {
            if ($item->ativo()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Itens agrupados pelo `bloco`, na ordem em que aparecem (sem bloco: chave '').
     *
     * @return array<string, list<ItemDoMenu>>
     */
    public function blocos(): array
    {
        $blocos = [];
        foreach ($this->itens as $item) {
            $blocos[$item->bloco ?? ''][] = $item;
        }

        return $blocos;
    }
}
