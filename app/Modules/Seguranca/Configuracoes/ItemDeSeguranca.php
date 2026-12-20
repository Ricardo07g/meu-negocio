<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/**
 * Um item da tela Seguranca > Configuracoes. A tela, a nota e a rota de mudanca leem
 * so o catalogo; item novo = classe nova + uma linha no provider.
 */
interface ItemDeSeguranca
{
    /** Chave estavel (rota e testes): nunca muda depois de publicada. */
    public function chave(): string;

    public function nome(): string;

    public function descricao(): string;

    /** Classe Feather, ex.: `feather-shield`. */
    public function icone(): string;

    public function peso(): int;

    /** Regra do sistema, sem chave: conta na nota e nao pode ser mudada. */
    public function sempreAtivo(): bool;

    /**
     * @return list<string> o que muda para a equipe ao ativar
     */
    public function oQueMuda(): array;

    public function semIsso(): string;

    public function comoFunciona(): string;

    public function ativo(Rede $rede): bool;

    /** @throws \LogicException quando `sempreAtivo()` */
    public function definir(Rede $rede, bool $ativo): void;
}
