<?php

declare(strict_types=1);

namespace App\Support\Menu;

/**
 * Um bloco do menu lateral, com o titulo em caixa alta do tema (`nxl-caption`). Sem titulo, os itens
 * ficam soltos no topo (o "Inicio").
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
    ) {}
}
