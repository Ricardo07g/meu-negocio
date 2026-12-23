<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/**
 * Avisos de seguranca por e-mail (GuardaBot parte 2, fase B). Os textos sao
 * genericos de proposito: dizem o que aconteceu, nunca o motivo tecnico.
 */
enum TipoAviso: string
{
    case UsuarioCriado = 'usuario_criado';
    case AdminInativado = 'admin_inativado';
    case UsuarioSuspenso = 'usuario_suspenso';
    case UsuarioReativado = 'usuario_reativado';
    case PermissaoAlterada = 'permissao_alterada';
    case ExigenciaDoisFatoresAlterada = 'exigencia_dois_fatores_alterada';
    case ConfirmacaoDaRedeAlterada = 'exigencia_dois_fatores_exportar_alterada';
    case TrocaDeSenhaPeriodicaAlterada = 'troca_de_senha_periodica_alterada';
    case TrocaDeSenhaPedida = 'troca_de_senha_pedida';
    case ComputadorAutorizadoAlterado = 'computador_autorizado_alterado';
    case AutomacaoAlta = 'automacao_alta';
    case EmailAlterado = 'email_alterado';
    case SenhaAlterada = 'senha_alterada';
    case DoisFatoresDesligado = 'dois_fatores_desligado';
    case ContaBloqueadaPorErros = 'conta_bloqueada_por_erros';
    case ContaDeUsuarioBloqueada = 'conta_de_usuario_bloqueada';
    case Resumo = 'resumo';

    public function assunto(): string
    {
        return match ($this) {
            self::UsuarioCriado => 'Novo usuário criado — Meu Negócio',
            self::AdminInativado => 'Um Admin da sua rede foi inativado — Meu Negócio',
            self::UsuarioSuspenso => 'Conta suspensa por segurança — Meu Negócio',
            self::UsuarioReativado => 'Conta reativada — Meu Negócio',
            self::PermissaoAlterada => 'Permissões alteradas — Meu Negócio',
            self::ExigenciaDoisFatoresAlterada => 'Exigência de verificação em duas etapas alterada — Meu Negócio',
            self::ConfirmacaoDaRedeAlterada => 'Confirmação de identidade alterada — Meu Negócio',
            self::TrocaDeSenhaPeriodicaAlterada => 'Troca de senha periódica alterada — Meu Negócio',
            self::TrocaDeSenhaPedida => 'Troca de senha pedida a toda a equipe — Meu Negócio',
            self::ComputadorAutorizadoAlterado => 'Acesso só por computador autorizado alterado — Meu Negócio',
            self::AutomacaoAlta => 'Atividade incomum detectada — Meu Negócio',
            self::EmailAlterado => 'E-mail da conta alterado — Meu Negócio',
            self::SenhaAlterada => 'Senha alterada — Meu Negócio',
            self::DoisFatoresDesligado => 'Verificação em duas etapas desligada — Meu Negócio',
            self::ContaBloqueadaPorErros => 'Sua conta foi bloqueada por 10 minutos — Meu Negócio',
            self::ContaDeUsuarioBloqueada => 'Conta bloqueada por erros na confirmação — Meu Negócio',
            self::Resumo => 'Muitos avisos de segurança — Meu Negócio',
        };
    }

    public function texto(): string
    {
        return match ($this) {
            self::UsuarioCriado => 'Um novo usuário foi criado na sua rede.',
            self::AdminInativado => 'Uma conta de Admin da sua rede foi inativada. Ela não entra no sistema até ser ativada de novo na lista de usuários.',
            self::UsuarioSuspenso => 'Uma conta da sua rede foi suspensa por segurança.',
            self::UsuarioReativado => 'Uma conta suspensa da sua rede foi reativada.',
            self::PermissaoAlterada => 'As permissões de um usuário da sua rede foram alteradas.',
            self::ExigenciaDoisFatoresAlterada => 'A exigência de verificação em duas etapas da sua rede foi alterada.',
            self::ConfirmacaoDaRedeAlterada => 'A confirmação de identidade da sua rede foi alterada (ligada, desligada ou com outras escolhas). Os detalhes estão na auditoria.',
            self::TrocaDeSenhaPeriodicaAlterada => 'A troca de senha periódica da sua rede foi alterada.',
            self::TrocaDeSenhaPedida => 'Foi pedido que toda a equipe da sua rede crie uma senha nova.',
            self::ComputadorAutorizadoAlterado => 'A exigência de computador autorizado da sua rede foi alterada (ligada, desligada ou com outro prazo). Os detalhes estão na auditoria.',
            self::AutomacaoAlta => 'Detectamos uma atividade incomum em uma conta da sua rede.',
            self::EmailAlterado => 'O e-mail da sua conta foi alterado.',
            self::SenhaAlterada => 'A senha da sua conta foi alterada.',
            self::DoisFatoresDesligado => 'A verificação em duas etapas da sua conta foi desligada.',
            self::ContaBloqueadaPorErros => 'Alguém tentou entrar ou confirmar uma ação na sua conta e errou a confirmação 5 vezes (o código do aplicativo ou a senha). A conta ficou bloqueada por 10 minutos. Se não foi você, troque a senha.',
            self::ContaDeUsuarioBloqueada => 'Uma conta da sua rede ficou bloqueada por 10 minutos por erros na confirmação (código do aplicativo ou senha). Ela libera sozinha.',
            self::Resumo => 'Houve muitos avisos de segurança em pouco tempo. Os próximos serão retidos por um período; confira o sistema.',
        };
    }
}
