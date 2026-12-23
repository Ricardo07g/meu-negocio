<?php

declare(strict_types=1);

namespace App\Support\Menu;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Tenant\Models\{Fatura, Plano};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Services\AprovacoesDeDesconto;

/**
 * Monta o menu lateral para a pessoa logada: cada item aparece so para quem tem a permissao da tela
 * (a mesma que a rota exige) e, no financeiro e no estoque, so quando a licenca da unidade em
 * contexto inclui o modulo (ADR-0013).
 *
 * Secao sem nenhum item visivel nao e devolvida — o titulo "Financeiro" sozinho, sem nada embaixo,
 * prometia uma area que a pessoa nao consegue abrir.
 *
 * Ordem das secoes: o trabalho do dia (Atendimento) primeiro, depois cadastros, dinheiro, estoque e,
 * por ultimo, a administracao da conta.
 */
final class MenuLateral
{
    /**
     * @return list<SecaoDoMenu>
     */
    public static function para(Usuario $usuario, ?Plano $plano): array
    {
        $temFinanceiro = (bool) $plano?->tem_financeiro;
        $temEstoque = (bool) $plano?->tem_estoque;

        $secoes = [
            new SecaoDoMenu('inicio', null, [
                new ItemDoMenu('Início', 'feather-airplay', 'dashboard', ['dashboard']),
            ]),

            new SecaoDoMenu('atendimento', 'Atendimento', self::visiveis([
                $usuario->can('agendamento.ver')
                    ? new ItemDoMenu('Agenda', 'feather-calendar', 'agenda.index', ['agenda.*']) : null,
                $usuario->can('agendamento.ver')
                    ? new ItemDoMenu('Vendas', 'feather-shopping-bag', 'vendas.index', ['vendas.*']) : null,
                // Vale em todos os planos (ADR-0040). O selo conta so o que a pessoa pode decidir.
                $usuario->can('viewAny', AprovacaoDeDesconto::class)
                    ? new ItemDoMenu('Aprovações de desconto', 'feather-percent', 'aprovacoes-desconto.index', ['aprovacoes-desconto.*'],
                        contador: self::descontosEsperando($usuario),
                        descricaoDoContador: 'descontos esperando') : null,
            ])),

            new SecaoDoMenu('cadastros', 'Cadastros', self::visiveis([
                $usuario->can('cliente.ver')
                    ? new ItemDoMenu('Clientes', 'feather-users', 'clientes.index', ['clientes.index', 'clientes.create', 'clientes.show', 'clientes.edit']) : null,
                // A carteira e o valor de cada cliente: pede tambem o financeiro (CarteiraController).
                $usuario->can('cliente.ver') && $usuario->can('pagamento.ver')
                    ? new ItemDoMenu('Carteira de clientes', 'feather-pie-chart', 'clientes.carteira', ['clientes.carteira']) : null,
                $usuario->can('produto.ver')
                    ? new ItemDoMenu('Produtos', 'feather-package', 'produtos.index', ['produtos.*']) : null,
                $usuario->can('produto.ver')
                    ? new ItemDoMenu('Categorias de produto', 'feather-tag', 'categorias-produto.index', ['categorias-produto.*']) : null,
                $usuario->can('servico.ver')
                    ? new ItemDoMenu('Serviços', 'feather-briefcase', 'servicos.index', ['servicos.*']) : null,
            ])),

            new SecaoDoMenu('financeiro', 'Financeiro', ! $temFinanceiro ? [] : self::visiveis([
                $usuario->can('pagamento.ver')
                    ? new ItemDoMenu('Contas a Receber', 'feather-dollar-sign', 'pagamentos.index', ['pagamentos.*', 'parcelas-pagamento.*']) : null,
                $usuario->can('despesa.ver')
                    ? new ItemDoMenu('Contas a Pagar', 'feather-trending-down', 'despesas.index', ['despesas.*', 'parcelas-despesa.*']) : null,
                $usuario->can('financeiro.ver')
                    ? new ItemDoMenu('Caixa', 'feather-inbox', 'caixas.index', ['caixas.index', 'caixas.show']) : null,
                // Recebimentos por periodo: a casa unica do "o que entrou, por forma" (ADR-0011),
                // inclusive cartao/pix que nao passam pela gaveta.
                $usuario->can('financeiro.ver')
                    ? new ItemDoMenu('Recebimentos', 'feather-bar-chart-2', 'caixas.recebimentos', ['caixas.recebimentos']) : null,
                $usuario->can('conta.ver')
                    ? new ItemDoMenu('Contas', 'feather-layers', 'contas.index', ['contas.*']) : null,
                $usuario->can('forma_pagamento.ver')
                    ? new ItemDoMenu('Formas de Pagamento', 'feather-credit-card', 'formas-pagamento.index', ['formas-pagamento.*']) : null,
                $usuario->can('categoria_despesa.ver')
                    ? new ItemDoMenu('Categorias de despesa', 'feather-tag', 'categorias-despesa.index', ['categorias-despesa.*']) : null,
            ])),

            new SecaoDoMenu('estoque', 'Estoque', ! $temEstoque ? [] : self::visiveis([
                $usuario->can('movimento_estoque.ver')
                    ? new ItemDoMenu('Movimentações', 'feather-repeat', 'movimentos-estoque.index', ['movimentos-estoque.*']) : null,
            ])),

            new SecaoDoMenu('administracao', 'Administração', self::visiveis([
                self::seguranca($usuario),
                $usuario->can('usuario.ver')
                    ? new ItemDoMenu('Usuários', 'feather-user', 'usuarios.index', ['usuarios.*']) : null,
                $usuario->can('empresa.ver')
                    ? new ItemDoMenu('Minhas Empresas', 'feather-home', 'empresas.index', ['empresas.*']) : null,
                // Preco e fatura sao assunto do dono da conta (FaturaPolicy: so o Admin).
                $usuario->can('viewAny', Fatura::class)
                    ? new ItemDoMenu('Minha Assinatura', 'feather-file-text', 'assinatura.index', ['assinatura.*']) : null,
            ])),
        ];

        return array_values(array_filter($secoes, fn (SecaoDoMenu $secao): bool => $secao->itens !== []));
    }

    /**
     * Seguranca: configuracoes (so o Admin da rede), computadores (so o Admin do sistema), auditoria (so o Admin: traz IP e navegador de
     * toda a equipe) e perfis de acesso. Configuracoes marca o menu pelo nome EXATO da rota: a tela
     * que explica o codigo do celular (`seguranca.exige-2fa`) serve a qualquer perfil e nao pode
     * abrir o menu do Admin.
     */
    private static function seguranca(Usuario $usuario): ?ItemDoMenu
    {
        $filhos = self::visiveis([
            $usuario->can('configurarSeguranca', $usuario->rede)
                ? new ItemDoMenu('Configurações', '', 'seguranca.configuracoes', ['seguranca.configuracoes']) : null,
            // Pedidos de computador (ADR-0037): o selo conta os que esperam, so num navegador liberado.
            $usuario->can('viewAny', AutorizacaoDeComputador::class)
                ? new ItemDoMenu('Computadores', '', 'seguranca.computadores', ['seguranca.computadores'],
                    contador: app(ComputadorAutorizado::class)->contadorDoMenu($usuario, request()),
                    descricaoDoContador: 'pedidos esperando') : null,
            $usuario->can('viewAny', Atividade::class)
                ? new ItemDoMenu('Auditoria', '', 'auditoria.index', ['auditoria.*']) : null,
            $usuario->can('papel.ver')
                ? new ItemDoMenu('Perfis de Acesso', '', 'perfis-acesso.index', ['perfis-acesso.*']) : null,
        ]);

        return $filhos === [] ? null : new ItemDoMenu('Segurança', 'feather-shield', filhos: $filhos);
    }

    /** Num navegador que o Admin ainda nao liberou (ADR-0037), nem o numero aparece. */
    private static function descontosEsperando(Usuario $usuario): int
    {
        return ! $usuario->precisaConfigurarDoisFatores() && app(ComputadorAutorizado::class)->navegadorLiberado($usuario, request())
            ? app(AprovacoesDeDesconto::class)->pendentesPara($usuario)->count()
            : 0;
    }

    /**
     * @param  array<int, ItemDoMenu|null>  $itens
     * @return list<ItemDoMenu>
     */
    private static function visiveis(array $itens): array
    {
        return array_values(array_filter($itens));
    }
}
