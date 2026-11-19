<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Caixa\Models\Caixa;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Eloquent\Builder;

/**
 * O que merece o olhar do dono no topo do dia. Cada tipo e uma regra sobre as colunas e o
 * `properties` da trilha (consulta SQL — vale para o dia inteiro, sem carregar linha a linha).
 *
 * As regras leem o que os registros gravam de verdade: o trait RegistraAtividade grava
 * `event` = created/updated/deleted e, no updated, so os campos que mudaram em
 * `properties.attributes` (enum pelo valor, ex.: "cancelado"); os registros manuais usam as
 * descricoes abaixo. Os testes do relatorio exercitam cada regra pelo fluxo real.
 */
enum TipoPontoDeAtencao: string
{
    case Exclusao = 'exclusao';
    case Cancelamento = 'cancelamento';
    case Estorno = 'estorno';
    case CaixaReaberto = 'caixa_reaberto';
    case AlteracaoDeValor = 'alteracao_de_valor';
    case PerfilOuPermissao = 'perfil_ou_permissao';
    case DoisFatoresDesligado = 'dois_fatores_desligado';
    case EntradaFalha = 'entrada_falha';

    /**
     * Status de cancelamento dos models auditados (agendamento, venda, titulo, parcela,
     * despesa: StatusAgendamento, StatusVendaEtapas, StatusVendaProduto, StatusPagamento,
     * StatusParcela, StatusDespesa).
     */
    private const STATUS_CANCELADO = ['cancelado', 'cancelada'];

    /**
     * Campos de valor/preco dos models auditados. Fora de proposito: `valor_pago` (anda a
     * cada recebimento), `saldo_*` do caixa (contagem da gaveta no fechamento) e as taxas da
     * forma de pagamento (configuracao, nao preco).
     */
    private const CAMPOS_DE_VALOR = [
        'valor', 'valor_total', 'valor_venda', 'valor_custo', 'subtotal', 'desconto', 'acrescimo', 'multa', 'juros',
    ];

    /** DoisFatoresService: o usuario desligou, o Admin/suporte zerou ou a rede deixou de exigir. */
    private const DOIS_FATORES_DESLIGADO = [
        'Verificação em duas etapas desativada',
        'Verificação em duas etapas redefinida pelo administrador',
        'Verificação em duas etapas redefinida pelo suporte',
        'Rede deixou de exigir verificação em duas etapas',
    ];

    /** RegistroDeAcessos::tentativa (LoginController e DesafioDoisFatoresController). */
    private const ENTRADA_FALHA = [
        'Tentativa de entrada com senha incorreta',
        'Tentativa de entrada em conta inativa',
        'Código de verificação incorreto',
    ];

    public function label(): string
    {
        return match ($this) {
            self::Exclusao => 'Exclusão',
            self::Cancelamento => 'Cancelamento',
            self::Estorno => 'Estorno',
            self::CaixaReaberto => 'Caixa reaberto',
            self::AlteracaoDeValor => 'Alteração de valor',
            self::PerfilOuPermissao => 'Perfil ou permissões',
            self::DoisFatoresDesligado => 'Verificação em duas etapas desligada',
            self::EntradaFalha => 'Tentativa de entrada',
        };
    }

    /**
     * Restringe a consulta da trilha as atividades deste tipo. Use dentro de um `where`
     * aninhado: as condicoes aqui sao "e" entre si.
     *
     * @param  Builder<Atividade>  $consulta
     */
    public function restringir(Builder $consulta): void
    {
        match ($this) {
            self::Exclusao => $consulta->where('event', 'deleted'),

            self::Cancelamento => $consulta
                ->where('event', 'updated')
                ->whereIn('properties->attributes->status', self::STATUS_CANCELADO),

            // Titulo estornado ou baixa marcada como estornada (CaixaService::estornarPagamento).
            self::Estorno => $consulta
                ->where('event', 'updated')
                ->where(fn (Builder $ou) => $ou
                    ->where('properties->attributes->status', 'estornado')
                    ->orWhereNotNull('properties->attributes->estornado_em')),

            self::CaixaReaberto => $consulta
                ->where('subject_type', (new Caixa)->getMorphClass())
                ->where('description', 'Caixa reaberto'),

            self::AlteracaoDeValor => $consulta
                ->where('event', 'updated')
                ->where(function (Builder $ou): void {
                    foreach (self::CAMPOS_DE_VALOR as $campo) {
                        $ou->orWhereJsonContainsKey("properties->attributes->{$campo}");
                    }
                }),

            // Perfil de acesso criado/alterado/excluido, ou o perfil de um usuario trocado.
            self::PerfilOuPermissao => $consulta->where(fn (Builder $ou) => $ou
                ->where('subject_type', (new PerfilAcesso)->getMorphClass())
                ->orWhere(fn (Builder $usuario) => $usuario
                    ->where('subject_type', (new Usuario)->getMorphClass())
                    ->whereJsonContainsKey('properties->perfil'))),

            self::DoisFatoresDesligado => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->whereIn('description', self::DOIS_FATORES_DESLIGADO),

            self::EntradaFalha => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->whereIn('description', self::ENTRADA_FALHA),
        };
    }
}
