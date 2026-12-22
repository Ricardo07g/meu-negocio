<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

/**
 * Item que fica FORA da nota (spec 2026-12-22, 8.7): uma escolha do negocio, nao um degrau de
 * seguranca que toda rede deveria subir. Peso 0, a tela mostra "Opcional: nao muda a nota" no
 * lugar de "+N pts" e o `CatalogoDeSeguranca::faltam()` o ignora.
 */
interface ItemOpcional {}
