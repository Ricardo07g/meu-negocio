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
}
