<?php

declare(strict_types=1);

namespace App\Modules\Dashboard\Support;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Models\Caixa;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Despesa\Models\Despesa;
use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;

/**
 * Atalhos do painel: as tarefas mais frequentes da pessoa, um clique a partir do inicio. Cada atalho
 * passa pela MESMA Policy da tela de destino — atalho que leva a um "sem permissao" seria pior que
 * nenhum. Os do financeiro tambem exigem a licenca com o modulo (ADR-0013).
 */
final class AtalhosDoPainel
{
    /**
     * @return list<array{rotulo: string, icone: string, url: string, principal: bool}>
     */
    public static function para(Usuario $usuario, ?Plano $plano): array
    {
        $financeiro = (bool) $plano?->tem_financeiro;

        $atalhos = [
            // Venda (servico ou produto) e agendamento compartilham a permissao de agendar.
            $usuario->can('create', Agendamento::class)
                ? ['rotulo' => 'Nova venda', 'icone' => 'feather-shopping-bag', 'url' => route('vendas.create'), 'principal' => true] : null,
            $usuario->can('create', Cliente::class)
                ? ['rotulo' => 'Novo cliente', 'icone' => 'feather-user-plus', 'url' => route('clientes.create'), 'principal' => false] : null,
            $financeiro && $usuario->can('viewAny', Caixa::class)
                ? ['rotulo' => 'Caixa do dia', 'icone' => 'feather-inbox', 'url' => route('caixas.index'), 'principal' => false] : null,
            $financeiro && $usuario->can('create', Despesa::class)
                ? ['rotulo' => 'Nova despesa', 'icone' => 'feather-trending-down', 'url' => route('despesas.create'), 'principal' => false] : null,
        ];

        return array_values(array_filter($atalhos));
    }
}
