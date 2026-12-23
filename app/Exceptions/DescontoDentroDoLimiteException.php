<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Pediram aprovacao para uma venda que ja cabe no limite de quem vende (ADR-0040). A tela so chega
 * aqui com o limite antigo na memoria (ele subiu com a venda aberta): o codigo estavel e o limite de
 * agora deixam ela voltar a "Salvar venda", em vez de mandar salvar sem oferecer o botao.
 */
class DescontoDentroDoLimiteException extends NegocioException
{
    public const CODIGO = 'dentro_do_limite';

    /** @param float|null $limite o limite atual, em % (`null` = sem limite) */
    public function __construct(public readonly ?float $limite)
    {
        parent::__construct('Esta venda está dentro do seu limite. Salve sem pedir aprovação.');
    }
}
