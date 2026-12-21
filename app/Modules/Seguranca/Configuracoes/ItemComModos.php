<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/** Item que, ligado, ainda tem um "como": a tela mostra os modos e a mudanca pede o codigo do app. */
interface ItemComModos
{
    /** @return array<string, string> valor => rotulo */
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
}
