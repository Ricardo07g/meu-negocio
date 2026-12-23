<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

/**
 * Descricao dos registros MANUAIS da trilha (os do trait RegistraAtividade usam o evento:
 * created/updated/deleted). Uma fonte so para quem grava e para quem le: os services e
 * controllers gravam `->log(Caso->value)`; os pontos de atencao e o Narrador reconhecem o
 * registro por este enum. O valor e o texto gravado em `description` — mudar um valor
 * deixa de reconhecer as linhas antigas, entao so acrescente casos.
 *
 * Detalhe que varia (conta, periodo, motivo, perfil) vai nas propriedades, nunca no texto.
 */
enum DescricaoAtividade: string
{
    /**
     * `properties.origem` da linha "Atribuiu o perfil ao usuario" gravada no CADASTRO de uma rede
     * nova (o dono recebe o Admin): marca explicita para os pontos de atencao nao alertarem o
     * nascimento da rede — sem depender de "ninguem logado", que tambem vale para console e job.
     */
    public const ORIGEM_CADASTRO_DA_REDE = 'cadastro';

    // ── Acessos (log `acessos`) ───────────────────────────────────────────
    case Entrou = 'Entrou';
    case Saiu = 'Saiu';
    case RedefiniuASenha = 'Redefiniu a senha';
    case ConfirmouOEmail = 'Confirmou o e-mail';

    /** Troca de senha logado: so o fato, nunca o valor (a senha nunca vai para a trilha). */
    case AlterouAPropriaSenha = 'Alterou a própria senha';

    /** Alguem (o Admin, ou quem edita usuarios) definiu a senha de OUTRA pessoa. */
    case SenhaRedefinidaPorOutraPessoa = 'Senha redefinida por outra pessoa';

    /** Tentativas que nao entraram: sem causer, o usuario como registro afetado. */
    case SenhaIncorreta = 'Tentativa de entrada com senha incorreta';
    case ContaInativa = 'Tentativa de entrada em conta inativa';
    case CodigoIncorreto = 'Código de verificação incorreto';

    case DoisFatoresAtivado = 'Verificação em duas etapas ativada';
    case DoisFatoresDesativado = 'Verificação em duas etapas desativada';
    case DoisFatoresRedefinidoPeloAdministrador = 'Verificação em duas etapas redefinida pelo administrador';
    case DoisFatoresRedefinidoPeloSuporte = 'Verificação em duas etapas redefinida pelo suporte';
    case CodigoDeRecuperacaoUsado = 'Código de recuperação usado no login';
    case CodigosDeRecuperacaoRegenerados = 'Códigos de recuperação regenerados';
    case RedePassouAExigirDoisFatores = 'Rede passou a exigir verificação em duas etapas';
    case RedeDeixouDeExigirDoisFatores = 'Rede deixou de exigir verificação em duas etapas';
    case RedePassouAExigirDoisFatoresParaExportar = 'Rede passou a exigir verificação em duas etapas para exportar';
    case RedeDeixouDeExigirDoisFatoresParaExportar = 'Rede deixou de exigir verificação em duas etapas para exportar';
    case ModoDaExportacaoAlterado = 'Mudou como o código é pedido para exportar';
    case ConfirmacaoDaRedeLigada = 'Rede ligou a confirmação de identidade';
    case ConfirmacaoDaRedeDesligada = 'Rede desligou a confirmação de identidade';
    case AjusteDaConfirmacaoAlterado = 'Mudou a confirmação de identidade';

    /** Troca de senha periodica (spec 2026-12-21): o periodo vai em `properties.dias` ou `de`/`para`. */
    case RedePassouAExigirTrocaDeSenhaPeriodica = 'Rede passou a exigir troca de senha periódica';
    case RedeDeixouDeExigirTrocaDeSenhaPeriodica = 'Rede deixou de exigir troca de senha periódica';
    case PeriodoDaTrocaDeSenhaAlterado = 'Mudou o período da troca de senha';

    /** O Admin pediu a troca de senha de toda a equipe (`properties.quando` e `vale_a_partir`, em UTC). */
    case PediuTrocaDeSenhaDaEquipe = 'Pediu a troca de senha de toda a equipe';

    // Computador autorizado (ADR-0037): pedido, decisao do Admin e a chave/prazo da rede.
    case PediuAutorizacaoDeComputador = 'Pediu autorização de computador';
    case AutorizouComputador = 'Autorizou um computador';
    case RecusouComputador = 'Recusou um computador';
    case RevogouComputador = 'Revogou um computador';
    case RedePassouAExigirComputadorAutorizado = 'Rede passou a exigir computador autorizado';
    case RedeDeixouDeExigirComputadorAutorizado = 'Rede deixou de exigir computador autorizado';
    case PrazoDoComputadorAutorizadoAlterado = 'Mudou o prazo do computador autorizado';

    /** Usuario logado recebeu 403 de uma Policy/Gate (rota e metodo nas propriedades; nunca o payload). */
    case AcaoNegada = 'Ação negada por falta de permissão';

    // Seguranca (GuardaBot parte 2, fase B). Suspensao e automacao sao do sistema (sem causer);
    // o motivo da suspensao, o nivel e os NOMES dos motivos da automacao vao nas propriedades.
    case ContaSuspensa = 'Conta suspensa por segurança';
    case ContaReativada = 'Conta reativada';
    case EntradaDeContaSuspensa = 'Tentativa de entrada em conta suspensa';
    case IdentidadeConfirmada = 'Identidade confirmada';
    case IdentidadeRecusada = 'Confirmação de identidade recusada';
    case AutomacaoDetectada = 'Atividade automatizada detectada';

    /**
     * 5 erros de codigo (login, "Confirme que e voce" ou Configuracoes) bloquearam a conta por
     * 10 minutos (BloqueioDeConta). Sem causer — quem errou nao e identificado; o lugar vai em
     * `properties.origem` (OrigemDoBloqueio). Conta como tentativa de entrada (ponto de atencao).
     */
    case ContaBloqueadaPorErrosDeCodigo = 'Conta bloqueada por 10 minutos por erros no código';

    // ── Alteracoes com diff proprio (log `alteracoes`) ────────────────────
    /** Aprovacao de desconto a distancia (ADR-0040): valores, percentual e motivo nas propriedades. */
    case PediuAprovacaoDeDesconto = 'Pediu aprovação de desconto';
    case CancelouPedidoDeDesconto = 'Cancelou o pedido de desconto';
    case PedidoDeDescontoVenceu = 'Pedido de desconto venceu';
    case AprovouDesconto = 'Aprovou um desconto';
    case RecusouDesconto = 'Recusou um desconto';
    case UsouAprovacaoDeDesconto = 'Usou a aprovação de desconto';

    case CaixaReaberto = 'Caixa reaberto';
    case CriouPerfilDeAcesso = 'Criou o perfil de acesso';
    case AlterouPerfilDeAcesso = 'Alterou o perfil de acesso';
    case ExcluiuPerfilDeAcesso = 'Excluiu o perfil de acesso';
    case AtribuiuPerfilAoUsuario = 'Atribuiu o perfil ao usuário';
    case AlterouPerfilDoUsuario = 'Alterou o perfil do usuário';
    case InativouUsuario = 'Inativou o usuário';
    case AtivouUsuario = 'Ativou o usuário de novo';

    // ── Exportacoes (log `exportacoes`) ───────────────────────────────────
    case ExportouExtrato = 'Exportou o extrato';
    case BaixouExtrato = 'Baixou o extrato';

    /** A auditoria da auditoria: planilha do periodo ou PDF do dia (de/ate/formato/filtros nas propriedades). */
    case ExportouAuditoria = 'Exportou a auditoria';

    /** @return list<self> tentativas de entrada que falharam */
    public static function tentativasDeEntrada(): array
    {
        return [self::SenhaIncorreta, self::ContaInativa, self::CodigoIncorreto, self::EntradaDeContaSuspensa, self::ContaBloqueadaPorErrosDeCodigo];
    }

    /** @return list<self> automacao detectada e a conta suspensa por ela (ponto de atencao proprio) */
    public static function suspeitasDeAutomacao(): array
    {
        return [self::AutomacaoDetectada, self::ContaSuspensa];
    }

    /** @return list<self> o 2FA de alguem (ou a exigencia da rede) deixou de valer */
    public static function doisFatoresDesligado(): array
    {
        return [
            self::DoisFatoresDesativado,
            self::DoisFatoresRedefinidoPeloAdministrador,
            self::DoisFatoresRedefinidoPeloSuporte,
            self::RedeDeixouDeExigirDoisFatores,
            self::RedeDeixouDeExigirDoisFatoresParaExportar,
            self::ConfirmacaoDaRedeDesligada,
        ];
    }

    /**
     * @param  list<self>  $casos
     * @return list<string> os textos gravados
     */
    public static function valores(array $casos): array
    {
        return array_map(fn (self $caso): string => $caso->value, $casos);
    }

    /** Em que log (categoria da trilha) o registro e gravado. */
    public function categoria(): CategoriaAuditoria
    {
        return match ($this) {
            self::Entrou, self::Saiu, self::RedefiniuASenha, self::ConfirmouOEmail,
            self::AlterouAPropriaSenha, self::SenhaRedefinidaPorOutraPessoa,
            self::SenhaIncorreta, self::ContaInativa, self::CodigoIncorreto,
            self::DoisFatoresAtivado, self::DoisFatoresDesativado,
            self::DoisFatoresRedefinidoPeloAdministrador, self::DoisFatoresRedefinidoPeloSuporte,
            self::CodigoDeRecuperacaoUsado, self::CodigosDeRecuperacaoRegenerados,
            self::RedePassouAExigirDoisFatores, self::RedeDeixouDeExigirDoisFatores,
            self::RedePassouAExigirDoisFatoresParaExportar, self::RedeDeixouDeExigirDoisFatoresParaExportar,
            self::ModoDaExportacaoAlterado,
            self::ConfirmacaoDaRedeLigada, self::ConfirmacaoDaRedeDesligada, self::AjusteDaConfirmacaoAlterado,
            self::RedePassouAExigirTrocaDeSenhaPeriodica, self::RedeDeixouDeExigirTrocaDeSenhaPeriodica,
            self::PeriodoDaTrocaDeSenhaAlterado, self::PediuTrocaDeSenhaDaEquipe,
            self::PediuAutorizacaoDeComputador, self::AutorizouComputador, self::RecusouComputador,
            self::RevogouComputador, self::RedePassouAExigirComputadorAutorizado,
            self::RedeDeixouDeExigirComputadorAutorizado, self::PrazoDoComputadorAutorizadoAlterado,
            self::AcaoNegada,
            self::ContaSuspensa, self::ContaReativada, self::EntradaDeContaSuspensa,
            self::IdentidadeConfirmada, self::IdentidadeRecusada, self::AutomacaoDetectada,
            self::ContaBloqueadaPorErrosDeCodigo => CategoriaAuditoria::Acessos,

            self::CaixaReaberto, self::CriouPerfilDeAcesso, self::AlterouPerfilDeAcesso,
            self::ExcluiuPerfilDeAcesso, self::AtribuiuPerfilAoUsuario, self::AlterouPerfilDoUsuario,
            self::InativouUsuario, self::AtivouUsuario,
            self::PediuAprovacaoDeDesconto, self::CancelouPedidoDeDesconto, self::PedidoDeDescontoVenceu,
            self::AprovouDesconto, self::RecusouDesconto, self::UsouAprovacaoDeDesconto => CategoriaAuditoria::Alteracoes,

            self::ExportouExtrato, self::BaixouExtrato, self::ExportouAuditoria => CategoriaAuditoria::Exportacoes,
        };
    }

    public function ehTentativaDeEntrada(): bool
    {
        return in_array($this, self::tentativasDeEntrada(), true);
    }
}
