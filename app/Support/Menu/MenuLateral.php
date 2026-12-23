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
 * Grupos de uso (visual novo, etapa 2): o trabalho do dia primeiro ("Dia a dia": agenda, vendas,
 * aprovacoes e o caixa), depois clientes e catalogo, dinheiro e estoque, e no fim o "Ajustes",
 * recolhido, com o que se mexe pouco (equipe e acesso; configuracao do negocio). Mudou so a
 * arrumacao: cada item leva a mesma regra de antes. A barra do celular (`BarraDoCelular`) le daqui.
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
                new ItemDoMenu('Início', 'feather-grid', 'dashboard', ['dashboard']),
            ]),
            new SecaoDoMenu('dia-a-dia', 'Dia a dia', self::visiveis([
                $usuario->can('agendamento.ver')
                    ? new ItemDoMenu('Agenda', 'feather-calendar', 'agenda.index', ['agenda.*']) : null,
                $usuario->can('agendamento.ver')
                    ? new ItemDoMenu('Vendas', 'feather-shopping-bag', 'vendas.index', ['vendas.*']) : null,
                // Vale em todos os planos (ADR-0040). O selo conta so o que a pessoa pode decidir.
                $usuario->can('viewAny', AprovacaoDeDesconto::class)
                    ? new ItemDoMenu('Aprovações de desconto', 'feather-percent', 'aprovacoes-desconto.index', ['aprovacoes-desconto.*'],
                        contador: self::descontosEsperando($usuario),
                        descricaoDoContador: 'descontos esperando') : null,
                // O caixa e trabalho do dia, mas continua sendo do financeiro: a licenca da unidade
                // precisa incluir o modulo, como quando ele morava no grupo Financeiro.
                $temFinanceiro && $usuario->can('financeiro.ver')
                    ? new ItemDoMenu('Caixa', 'feather-inbox', 'caixas.index', ['caixas.index', 'caixas.show']) : null,
            ])),
            new SecaoDoMenu('clientes', 'Clientes e catálogo', self::visiveis([
                $usuario->can('cliente.ver')
                    ? new ItemDoMenu('Clientes', 'feather-users', 'clientes.index', ['clientes.index', 'clientes.create', 'clientes.show', 'clientes.edit']) : null,
                // A carteira e o valor de cada cliente: pede tambem o financeiro (CarteiraController).
                $usuario->can('cliente.ver') && $usuario->can('pagamento.ver')
                    ? new ItemDoMenu('Carteira de clientes', 'feather-pie-chart', 'clientes.carteira', ['clientes.carteira']) : null,
                $usuario->can('produto.ver')
                    ? new ItemDoMenu('Produtos', 'feather-package', 'produtos.index', ['produtos.*']) : null,
                $usuario->can('servico.ver')
                    ? new ItemDoMenu('Serviços', 'feather-briefcase', 'servicos.index', ['servicos.*']) : null,
            ])),
            new SecaoDoMenu('financeiro', 'Financeiro', ! $temFinanceiro ? [] : self::visiveis([
                $usuario->can('pagamento.ver')
                    ? new ItemDoMenu('Contas a receber', 'feather-dollar-sign', 'pagamentos.index', ['pagamentos.*', 'parcelas-pagamento.*']) : null,
                $usuario->can('despesa.ver')
                    ? new ItemDoMenu('Contas a pagar', 'feather-trending-down', 'despesas.index', ['despesas.*', 'parcelas-despesa.*']) : null,
                // Recebimentos por periodo: a casa unica do "o que entrou, por forma" (ADR-0011),
                // inclusive cartao/pix que nao passam pela gaveta.
                $usuario->can('financeiro.ver')
                    ? new ItemDoMenu('Recebimentos', 'feather-bar-chart-2', 'caixas.recebimentos', ['caixas.recebimentos']) : null,
                $usuario->can('conta.ver')
                    ? new ItemDoMenu('Contas', 'feather-layers', 'contas.index', ['contas.*']) : null,
            ])),
            new SecaoDoMenu('estoque', 'Estoque', ! $temEstoque ? [] : self::visiveis([
                $usuario->can('movimento_estoque.ver')
                    ? new ItemDoMenu('Movimentações', 'feather-repeat', 'movimentos-estoque.index', ['movimentos-estoque.*']) : null,
            ])),
            new SecaoDoMenu('ajustes', 'Ajustes', self::ajustes($usuario, $temFinanceiro), recolhida: true),
        ];

        return array_values(array_filter($secoes, fn (SecaoDoMenu $secao): bool => $secao->itens !== []));
    }

    /**
     * O "Ajustes": o que se mexe pouco, em dois blocos. "Equipe e acesso" tem usuarios, perfis e a
     * antiga Seguranca (configuracoes so do Admin da rede, computadores so do Admin, auditoria so do
     * Admin: traz IP e navegador de toda a equipe). "Negocio" tem empresas, assinatura e as tabelas
     * de apoio. A tela de configuracoes marca o menu pelo nome EXATO da rota: a que explica o codigo
     * do celular (`seguranca.exige-2fa`) serve a qualquer perfil e nao pode abrir o "Ajustes" do Admin.
     *
     * @return list<ItemDoMenu>
     */
    private static function ajustes(Usuario $usuario, bool $temFinanceiro): array
    {
        $equipe = 'Equipe e acesso';
        $negocio = 'Negócio';

        return self::visiveis([
            $usuario->can('usuario.ver')
                ? new ItemDoMenu('Usuários', 'feather-user', 'usuarios.index', ['usuarios.*'], bloco: $equipe) : null,
            $usuario->can('papel.ver')
                ? new ItemDoMenu('Perfis de acesso', 'feather-key', 'perfis-acesso.index', ['perfis-acesso.*'], bloco: $equipe) : null,
            // Pedidos de computador (ADR-0037): o selo conta os que esperam, so num navegador liberado.
            $usuario->can('viewAny', AutorizacaoDeComputador::class)
                ? new ItemDoMenu('Computadores', 'feather-monitor', 'seguranca.computadores', ['seguranca.computadores'],
                    contador: app(ComputadorAutorizado::class)->contadorDoMenu($usuario, request()),
                    descricaoDoContador: 'pedidos esperando', bloco: $equipe) : null,
            $usuario->can('configurarSeguranca', $usuario->rede)
                ? new ItemDoMenu('Segurança', 'feather-shield', 'seguranca.configuracoes', ['seguranca.configuracoes'], bloco: $equipe) : null,
            $usuario->can('viewAny', Atividade::class)
                ? new ItemDoMenu('Auditoria', 'feather-list', 'auditoria.index', ['auditoria.*'], bloco: $equipe) : null,
            $usuario->can('empresa.ver')
                ? new ItemDoMenu('Minhas empresas', 'feather-home', 'empresas.index', ['empresas.*'], bloco: $negocio) : null,
            // Preco e fatura sao assunto do dono da conta (FaturaPolicy: so o Admin).
            $usuario->can('viewAny', Fatura::class)
                ? new ItemDoMenu('Minha assinatura', 'feather-file-text', 'assinatura.index', ['assinatura.*'], bloco: $negocio) : null,
            // Formas de pagamento e categorias de despesa vivem atras do `verificar.plano:financeiro`.
            $temFinanceiro && $usuario->can('forma_pagamento.ver')
                ? new ItemDoMenu('Formas de pagamento', 'feather-credit-card', 'formas-pagamento.index', ['formas-pagamento.*'], bloco: $negocio) : null,
            $usuario->can('produto.ver')
                ? new ItemDoMenu('Categorias de produto', 'feather-tag', 'categorias-produto.index', ['categorias-produto.*'], bloco: $negocio) : null,
            $temFinanceiro && $usuario->can('categoria_despesa.ver')
                ? new ItemDoMenu('Categorias de despesa', 'feather-tag', 'categorias-despesa.index', ['categorias-despesa.*'], bloco: $negocio) : null,
        ]);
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
