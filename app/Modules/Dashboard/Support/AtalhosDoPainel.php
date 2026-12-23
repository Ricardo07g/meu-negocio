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

        // Criar E listar: depois de salvar, a tela volta para a listagem do modulo. Quem cria sem
        // poder listar gravaria e cairia em "sem permissao" (e tentaria de novo, duplicando).
        $criaELista = fn (string $classe): bool => $usuario->can('create', $classe) && $usuario->can('viewAny', $classe);

        $atalhos = [
            // Venda (servico ou produto) e agendamento compartilham a permissao de agendar.
            $criaELista(Agendamento::class)
                ? ['rotulo' => 'Nova venda', 'icone' => 'feather-shopping-bag', 'url' => route('vendas.create', ['nova' => 1]), 'principal' => true] : null,
            $criaELista(Cliente::class)
                ? ['rotulo' => 'Novo cliente', 'icone' => 'feather-user-plus', 'url' => route('clientes.create'), 'principal' => false] : null,
            $financeiro && $usuario->can('viewAny', Caixa::class)
                ? ['rotulo' => 'Caixa do dia', 'icone' => 'feather-inbox', 'url' => route('caixas.index'), 'principal' => false] : null,
            $financeiro && $criaELista(Despesa::class)
                ? ['rotulo' => 'Nova despesa', 'icone' => 'feather-trending-down', 'url' => route('despesas.create'), 'principal' => false] : null,
        ];

        return array_values(array_filter($atalhos));
    }
}
