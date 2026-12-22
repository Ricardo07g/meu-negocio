<?php

declare(strict_types=1);

namespace App\Modules\Dashboard\Support;

use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;

/**
 * Quais blocos do painel inicial a pessoa ve. Cada bloco exige a MESMA permissao da tela de onde o
 * numero vem — o painel nao pode mostrar o que a pessoa nao abriria pelo menu:
 *
 * - agenda (agendamentos de hoje, proximos, status do mes): `agendamento.ver`;
 * - clientes e servicos (contagens do catalogo): `cliente.ver` / `servico.ver`;
 * - resultado (receita, despesa e o grafico de 6 meses) e caixa de hoje: `financeiro.ver` — e o que
 *   abre o Caixa e os Recebimentos, de onde saem esses valores;
 * - a receber (total e parcelas vencendo): `pagamento.ver`;
 * - contas (saldo da gaveta e extrato): `conta.ver`.
 *
 * Os blocos de dinheiro tambem exigem a licenca com financeiro na unidade em contexto (ADR-0013),
 * como o menu: no plano Gratis as telas de destino estao fechadas.
 */
final readonly class BlocosDoPainel
{
    public function __construct(
        public bool $agenda,
        public bool $clientes,
        public bool $servicos,
        public bool $resultado,
        public bool $caixa,
        public bool $aReceber,
        public bool $contas,
    ) {}

    public static function para(Usuario $usuario, ?Plano $plano): self
    {
        $financeiro = (bool) $plano?->tem_financeiro;

        return new self(
            agenda: $usuario->can('agendamento.ver'),
            clientes: $usuario->can('cliente.ver'),
            servicos: $usuario->can('servico.ver'),
            resultado: $financeiro && $usuario->can('financeiro.ver'),
            caixa: $financeiro && $usuario->can('financeiro.ver'),
            aReceber: $financeiro && $usuario->can('pagamento.ver'),
            contas: $financeiro && $usuario->can('conta.ver'),
        );
    }

    /** Algum numero para mostrar? Sem nenhum, o painel vira so a saudacao e os atalhos. */
    public function algum(): bool
    {
        return $this->agenda || $this->clientes || $this->servicos || $this->resultado
            || $this->caixa || $this->aReceber || $this->contas;
    }

    /** Ha algo da area financeira (para o titulo da secao). */
    public function algumFinanceiro(): bool
    {
        return $this->resultado || $this->aReceber || $this->contas;
    }
}
