<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Seguranca\Configuracoes\ItemDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use LogicException;

/** Regra do sistema (`Password::defaults`): sempre ativa, so conta na nota. */
final class SenhaForte implements ItemDeSeguranca
{
    public function chave(): string
    {
        return 'senha_forte';
    }

    public function nome(): string
    {
        return 'Senha forte';
    }

    public function descricao(): string
    {
        return 'Regra do sistema para todas as redes: senha mais longa, com letras e números, e sem repetir a atual.';
    }

    public function icone(): string
    {
        return 'feather-lock';
    }

    public function peso(): int
    {
        return 20;
    }

    public function sempreAtivo(): bool
    {
        return true;
    }

    public function oQueMuda(): array
    {
        return ['Vale na próxima troca de senha, no cadastro e na redefinição por e-mail. Quem já tem senha continua entrando normalmente.'];
    }

    public function semIsso(): string
    {
        return 'Senhas curtas e repetidas são as primeiras que robôs testam.';
    }

    public function comoFunciona(): string
    {
        return 'Não tem chave: está sempre ligada e já conta na nota da sua rede.';
    }

    public function ativo(Rede $rede): bool
    {
        return true;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        throw new LogicException('A senha forte é regra do sistema e não pode ser alterada.');
    }
}
