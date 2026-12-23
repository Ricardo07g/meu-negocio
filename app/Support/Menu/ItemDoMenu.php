<?php

declare(strict_types=1);

namespace App\Support\Menu;

/**
 * Um item do menu lateral: link direto ou grupo com subitens (`filhos`).
 *
 * `rotasAtivas` sao nomes de rota (aceitam `*`, como `routeIs`) em que o item fica marcado. O tema
 * so marca o link cuja URL e identica a da pagina; aqui o item continua aceso nas telas internas
 * (editar, detalhes, novo), que e onde a pessoa mais precisa saber onde esta.
 *
 * `contador` (> 0) vira um selo vermelho ao lado do rotulo, com `descricaoDoContador` para o leitor
 * de tela (ex.: os pedidos de computador esperando o Admin, ADR-0037).
 *
 * `bloco` separa os itens de uma secao recolhida em subgrupos com titulo (o "Ajustes": "Equipe e
 * acesso" e "Negocio").
 */
final readonly class ItemDoMenu
{
    /**
     * @param  list<string>  $rotasAtivas
     * @param  list<ItemDoMenu>  $filhos
     */
    public function __construct(
        public string $rotulo,
        public string $icone,
        public ?string $rota = null,
        public array $rotasAtivas = [],
        public array $filhos = [],
        public int $contador = 0,
        public string $descricaoDoContador = '',
        public ?string $bloco = null,
    ) {}

    public function url(): string
    {
        return $this->rota !== null ? route($this->rota) : '#';
    }

    public function temFilhos(): bool
    {
        return $this->filhos !== [];
    }

    public function ativo(): bool
    {
        if ($this->rotasAtivas !== [] && request()->routeIs(...$this->rotasAtivas)) {
            return true;
        }

        foreach ($this->filhos as $filho) {
            if ($filho->ativo()) {
                return true;
            }
        }

        return false;
    }
}
