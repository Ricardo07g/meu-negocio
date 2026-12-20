<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Configuracoes\ItemDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use LogicException;

/** `redes.exigir_2fa` (ADR-0022); a gravacao, a trilha e o aviso ja moram no DoisFatoresService. */
final class DoisFatoresObrigatorio implements ItemDeSeguranca
{
    public function __construct(private readonly DoisFatoresService $doisFatores) {}

    public function chave(): string
    {
        return 'dois_fatores_obrigatorio';
    }

    public function nome(): string
    {
        return 'Verificação em duas etapas obrigatória';
    }

    public function descricao(): string
    {
        return 'Todos da equipe precisam do código do aplicativo autenticador para entrar, além da senha.';
    }

    public function icone(): string
    {
        return 'feather-shield';
    }

    public function peso(): int
    {
        return 50;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    public function oQueMuda(): array
    {
        return ['Quem ainda não configurou é levado a configurar no próximo acesso. Sem configurar, a pessoa só acessa o Meu Perfil.'];
    }

    public function semIsso(): string
    {
        return 'Quem descobrir a senha de alguém da equipe entra no sistema como essa pessoa.';
    }

    public function comoFunciona(): string
    {
        return 'Cada pessoa usa um aplicativo como Google Authenticator ou Microsoft Authenticator no celular.';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->exigir_2fa;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ($this->sempreAtivo()) {
            throw new LogicException('Item sempre ativo não pode ser alterado.');
        }

        $this->doisFatores->definirExigencia($rede, $ativo);
    }
}
