<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Models\{BaixaDespesa, BaixaPagamento, Caixa};
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Conta\Models\Exportacao;
use App\Modules\Despesa\Models\{CategoriaDespesa, Despesa, ParcelaDespesa};
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\FormaPagamento\Models\{FormaPagamento, FormaPagamentoTaxa};
use App\Modules\Pagamento\Models\{Pagamento, ParcelaPagamento};
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Produto\Models\{CategoriaProduto, Produto};
use App\Modules\Servico\Models\Servico;
use App\Modules\Tenant\Models\{Empresa, HorarioAtendimento, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaEtapas, VendaProduto};
use Illuminate\Database\Eloquent\Model;

/**
 * Modulo (area do negocio) de uma atividade, pelo tipo do registro afetado (`subject_type`).
 *
 * Agrupa pelo que o dono reconhece, nao pela pasta do codigo: a baixa de um recebimento
 * mora no modulo Caixa, mas para quem le e "Recebimentos". Todo model auditado precisa
 * estar aqui (o teste RelatorioAuditoriaTest garante), senao o filtro nao o alcanca.
 */
enum ModuloAuditoria: string
{
    case Agenda = 'agenda';
    case Vendas = 'vendas';
    case Recebimentos = 'recebimentos';
    case Despesas = 'despesas';
    case Caixa = 'caixa';
    case Estoque = 'estoque';
    case Produtos = 'produtos';
    case Servicos = 'servicos';
    case Clientes = 'clientes';
    case FormasPagamento = 'formas_pagamento';
    case Extrato = 'extrato';
    case Usuarios = 'usuarios';
    case PerfisAcesso = 'perfis_acesso';
    case Unidades = 'unidades';
    case Rede = 'rede';

    public function label(): string
    {
        return match ($this) {
            self::Agenda => 'Agenda',
            self::Vendas => 'Vendas',
            self::Recebimentos => 'Recebimentos',
            self::Despesas => 'Despesas',
            self::Caixa => 'Caixa',
            self::Estoque => 'Estoque',
            self::Produtos => 'Produtos',
            self::Servicos => 'Serviços',
            self::Clientes => 'Clientes',
            self::FormasPagamento => 'Formas de pagamento',
            self::Extrato => 'Extrato',
            self::Usuarios => 'Usuários',
            self::PerfisAcesso => 'Perfis de acesso',
            self::Unidades => 'Unidades',
            self::Rede => 'Rede',
        };
    }

    /** Icone Feather do modulo — o mesmo do menu lateral, para o dono reconhecer a area. */
    public function icone(): string
    {
        return match ($this) {
            self::Agenda => 'feather-calendar',
            self::Vendas => 'feather-shopping-bag',
            self::Recebimentos => 'feather-dollar-sign',
            self::Despesas => 'feather-trending-down',
            self::Caixa => 'feather-inbox',
            self::Estoque => 'feather-repeat',
            self::Produtos => 'feather-package',
            self::Servicos => 'feather-briefcase',
            self::Clientes => 'feather-users',
            self::FormasPagamento => 'feather-credit-card',
            self::Extrato => 'feather-file-text',
            self::Usuarios => 'feather-user',
            self::PerfisAcesso => 'feather-shield',
            self::Unidades => 'feather-home',
            self::Rede => 'feather-globe',
        };
    }

    /** @return list<class-string<Model>> */
    public function models(): array
    {
        return match ($this) {
            self::Agenda => [Agendamento::class],
            self::Vendas => [VendaEtapas::class, VendaProduto::class, AprovacaoDeDesconto::class],
            self::Recebimentos => [Pagamento::class, ParcelaPagamento::class, BaixaPagamento::class],
            self::Despesas => [Despesa::class, ParcelaDespesa::class, BaixaDespesa::class, CategoriaDespesa::class],
            self::Caixa => [Caixa::class],
            self::Estoque => [MovimentoEstoque::class],
            self::Produtos => [Produto::class, CategoriaProduto::class],
            self::Servicos => [Servico::class],
            self::Clientes => [Cliente::class],
            self::FormasPagamento => [FormaPagamento::class, FormaPagamentoTaxa::class],
            self::Extrato => [Exportacao::class],
            self::Usuarios => [Usuario::class],
            self::PerfisAcesso => [PerfilAcesso::class],
            self::Unidades => [Empresa::class, HorarioAtendimento::class],
            self::Rede => [Rede::class],
        };
    }

    /**
     * Valores de `subject_type` deste modulo (respeita um morph map, se um dia houver).
     *
     * @return list<string>
     */
    public function tiposDeRegistro(): array
    {
        return array_map(fn (string $classe): string => (new $classe)->getMorphClass(), $this->models());
    }

    /** Modulo de um `subject_type` gravado na trilha, ou null (sem registro afetado ou tipo desconhecido). */
    public static function doTipoDeRegistro(?string $tipo): ?self
    {
        if ($tipo === null) {
            return null;
        }

        foreach (self::cases() as $modulo) {
            if (in_array($tipo, $modulo->tiposDeRegistro(), true)) {
                return $modulo;
            }
        }

        return null;
    }
}
