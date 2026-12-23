<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/**
 * Item que, ligado, tem varias escolhas (ADR-0038: a Confirmacao de identidade escolhe as partes, o
 * metodo, a validade do codigo e o modo da exportacao). Cada escolha e um grupo na tela; mudar uma
 * pede o codigo do app, como mudar o modo de um `ItemComModos`. Os textos moram no item.
 */
interface ItemComAjustes
{
    /** @return list<AjusteDoItem> as escolhas, na ordem da tela, com o valor gravado na rede */
    public function ajustes(Rede $rede): array;

    /**
     * A recusa do valor (fora da lista, nenhuma parte marcada, combinacao que nao vale) ou null.
     * Conferida ANTES do codigo: nao conta como erro dele. O nome da escolha ja existe (o servico
     * responde 404 para escolha desconhecida).
     *
     * @param  string|list<string>  $valor
     */
    public function recusaDoAjuste(Rede $rede, string $ajuste, string|array $valor): ?string;

    /**
     * Grava a escolha ja validada, com a linha da trilha e o aviso aos outros Admins.
     *
     * @param  string|list<string>  $valor
     * @return bool false quando ja estava assim (sem trilha nem aviso)
     */
    public function definirAjuste(Rede $rede, string $ajuste, string|array $valor): bool;

    /** A mensagem de sucesso depois de mudar a escolha. */
    public function confirmacaoDoAjuste(string $ajuste): string;

    /**
     * O que a janela de LIGAR mostra: as escolhas gravadas (sobrevivem a desligar e ligar).
     *
     * @return list<string>
     */
    public function oQueMudaAoLigar(Rede $rede): array;

    public function recusaDoItemDesligado(): string;

    /** O que a tela diz sob as escolhas com o item desligado. */
    public function avisoDosAjustesDesligados(): string;
}
