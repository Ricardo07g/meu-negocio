<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/**
 * Item que, ligado, ainda tem um "como" (o jeito de pedir o codigo para exportar, o periodo da
 * troca de senha): a tela mostra as opcoes e a mudanca pede o codigo do app. Os textos de cada
 * item moram nele — a tela, a janela e as recusas so os leem.
 */
interface ItemComModos
{
    /**
     * Valor => rotulo. Valor numerico ("30") vira chave inteira no array do PHP: quem le compara
     * como texto (`(string) $valor`), e o modo gravado (`modo()`) e sempre texto.
     *
     * @return array<int|string, string>
     */
    public function modos(): array;

    public function modo(Rede $rede): string;

    public function definirModo(Rede $rede, string $modo): void;

    /**
     * O que a janela de LIGAR o item mostra: o efeito no modo gravado da rede (o modo sobrevive a
     * desligar e ligar), nao todos os estados — esses ficam no (i).
     *
     * @return list<string>
     */
    public function oQueMudaAoLigar(Rede $rede): array;

    /** A legenda do grupo de opcoes na tela. */
    public function legendaDosModos(): string;

    /** A explicacao curta sob a opcao; vazia em todas = opcoes lado a lado. */
    public function explicacaoDoModo(string $modo): string;

    /** O que a janela diz ao escolher a opcao. */
    public function efeitoDoModo(string $modo): string;

    /** O titulo da janela ao escolher a opcao. */
    public function perguntaDoModo(string $modo): string;

    /** A frase de sucesso depois da mudanca (sem o "Registrado na auditoria."). */
    public function confirmacaoDoModo(string $modo): string;

    /** O aviso sob as opcoes travadas, com o item desligado. */
    public function avisoDosModosDesligados(): string;

    /** A recusa de uma opcao fora da lista. */
    public function recusaDoModoInvalido(): string;

    /** A recusa de escolher a opcao com o item desligado. */
    public function recusaDoItemDesligado(): string;
}
