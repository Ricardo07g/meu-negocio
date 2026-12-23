<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Caixa\Models\Caixa;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Configuracoes\Itens\ConfirmacaoDaRede;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use Illuminate\Database\Eloquent\Builder;

/**
 * O que merece o olhar do dono no topo do dia. Cada tipo e uma regra sobre as colunas e o
 * `properties` da trilha (consulta SQL — vale para o dia inteiro, sem carregar linha a linha).
 *
 * As regras leem o que os registros gravam de verdade: o trait RegistraAtividade grava
 * `event` = created/updated/deleted e, no updated, so os campos que mudaram em
 * `properties.attributes` (enum pelo valor, ex.: "cancelado"); os registros manuais sao
 * reconhecidos pela DescricaoAtividade — a mesma constante que quem grava usa. Os testes do
 * relatorio exercitam cada regra pelo fluxo real.
 */
enum TipoPontoDeAtencao: string
{
    case Exclusao = 'exclusao';
    case Cancelamento = 'cancelamento';
    case Estorno = 'estorno';
    case CaixaReaberto = 'caixa_reaberto';
    case AlteracaoDeValor = 'alteracao_de_valor';
    case DescontoRecusado = 'desconto_recusado';
    case PerfilOuPermissao = 'perfil_ou_permissao';
    case DoisFatoresDesligado = 'dois_fatores_desligado';
    case SenhaDeOutraPessoa = 'senha_de_outra_pessoa';
    case EntradaFalha = 'entrada_falha';
    case AcaoNegada = 'acao_negada';
    case Automacao = 'automacao';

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

    public function label(): string
    {
        return match ($this) {
            self::Exclusao => 'Exclusão',
            self::Cancelamento => 'Cancelamento',
            self::Estorno => 'Estorno',
            self::CaixaReaberto => 'Caixa reaberto',
            self::AlteracaoDeValor => 'Alteração de valor',
            self::DescontoRecusado => 'Desconto recusado',
            self::PerfilOuPermissao => 'Perfil ou permissões',
            self::DoisFatoresDesligado => 'Verificação em duas etapas desligada',
            self::SenhaDeOutraPessoa => 'Senha de outra pessoa redefinida',
            self::EntradaFalha => 'Tentativa de entrada',
            self::AcaoNegada => 'Ação negada',
            self::Automacao => 'Suspeita de automação',
        };
    }

    /** Cor do Bootstrap do selo: seguranca e exclusao em vermelho, o resto em amarelo. */
    public function cor(): string
    {
        return match ($this) {
            self::Exclusao, self::PerfilOuPermissao, self::DoisFatoresDesligado, self::SenhaDeOutraPessoa, self::EntradaFalha, self::AcaoNegada,
            self::Automacao => 'danger',
            self::Cancelamento, self::Estorno, self::CaixaReaberto, self::AlteracaoDeValor, self::DescontoRecusado => 'warning',
        };
    }

    /** Icone Feather (fonte CSS: `feather-nome`). */
    public function icone(): string
    {
        return match ($this) {
            self::Exclusao => 'feather-trash-2',
            self::Cancelamento => 'feather-x-circle',
            self::Estorno => 'feather-rotate-ccw',
            self::CaixaReaberto => 'feather-unlock',
            self::AlteracaoDeValor => 'feather-dollar-sign',
            self::DescontoRecusado => 'feather-percent',
            self::PerfilOuPermissao => 'feather-shield',
            self::DoisFatoresDesligado => 'feather-shield-off',
            self::SenhaDeOutraPessoa => 'feather-key',
            self::EntradaFalha => 'feather-alert-octagon',
            self::AcaoNegada => 'feather-slash',
            self::Automacao => 'feather-alert-triangle',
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
                ->where('description', DescricaoAtividade::CaixaReaberto->value),

            self::AlteracaoDeValor => $consulta
                ->where('event', 'updated')
                ->where(function (Builder $ou): void {
                    foreach (self::CAMPOS_DE_VALOR as $campo) {
                        $ou->orWhereJsonContainsKey("properties->attributes->{$campo}");
                    }
                }),

            // Pedido de desconto acima do limite que alguem recusou (ADR-0040).
            self::DescontoRecusado => $consulta
                ->where('subject_type', (new AprovacaoDeDesconto)->getMorphClass())
                ->where('description', DescricaoAtividade::RecusouDesconto->value),

            // Perfil de acesso criado/alterado/excluido; o perfil de um usuario trocado; ou o
            // Admin dado a uma pessoa nova. Contratar com perfil comum e rotina, e o dono que
            // cadastra a rede recebe o Admin — essa linha vem marcada (`properties.origem`) e
            // fica de fora; um Admin criado por console ou job, sem a marca, continua contando.
            self::PerfilOuPermissao => $consulta->where(fn (Builder $ou) => $ou
                ->where('subject_type', (new PerfilAcesso)->getMorphClass())
                ->orWhere(fn (Builder $troca) => $troca
                    ->where('subject_type', (new Usuario)->getMorphClass())
                    ->where('description', DescricaoAtividade::AlterouPerfilDoUsuario->value))
                ->orWhere(fn (Builder $admin) => $admin
                    ->where('subject_type', (new Usuario)->getMorphClass())
                    ->where('description', DescricaoAtividade::AtribuiuPerfilAoUsuario->value)
                    ->where('properties->perfil->depois', PerfilAcesso::ADMIN)
                    ->where(fn (Builder $semMarca) => $semMarca
                        ->whereNull('properties->origem')
                        ->orWhere('properties->origem', '!=', DescricaoAtividade::ORIGEM_CADASTRO_DA_REDE)))),

            // Inclui a escolha da confirmacao da rede que deixou de pedir o codigo do app (ADR-0038).
            self::DoisFatoresDesligado => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->where(fn (Builder $ou) => $ou
                    ->whereIn('description', DescricaoAtividade::valores(DescricaoAtividade::doisFatoresDesligado()))
                    ->orWhere(fn (Builder $afrouxou) => $afrouxou
                        ->where('description', DescricaoAtividade::AjusteDaConfirmacaoAlterado->value)
                        ->where('properties->'.ConfirmacaoDaRede::DEIXOU_DE_PEDIR_O_CODIGO, true))),

            // Mesma familia do 2FA redefinido pelo administrador: alguem passou a saber a senha
            // de outra pessoa. Trocar a propria senha e rotina.
            self::SenhaDeOutraPessoa => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->where('description', DescricaoAtividade::SenhaRedefinidaPorOutraPessoa->value),

            self::EntradaFalha => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->whereIn('description', DescricaoAtividade::valores(DescricaoAtividade::tentativasDeEntrada())),

            // Usuario logado barrado por Policy/Gate (RegistroDeNegacoes).
            self::AcaoNegada => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->where('description', DescricaoAtividade::AcaoNegada->value),

            // Resposta ao GuardaBot: a automacao detectada (medio ou alto, nunca em observacao)
            // e a conta suspensa por ela ou pelo estouro da confirmacao de identidade.
            self::Automacao => $consulta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->whereIn('description', DescricaoAtividade::valores(DescricaoAtividade::suspeitasDeAutomacao())),
        };
    }
}
