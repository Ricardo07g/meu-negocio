<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\MotivoTrocaDeSenha;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Events\{Login, Logout, PasswordReset, Verified};
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\{Auth, Log};

/**
 * Acessos na trilha de auditoria (log `acessos`): entradas, saidas e tentativas.
 *
 * Nunca grava senha, codigo de 2FA, token nem o e-mail digitado. O registro afetado e o
 * usuario (a rede vem dele); quem nao tem conta (e-mail inexistente) fica de fora da trilha
 * e vai so para o canal de log `seguranca`, com um hash do e-mail.
 */
class RegistroDeAcessos
{
    /** Chave do atributo da requisicao que o desafio do 2FA marca antes de autenticar. */
    public const VIA_DA_ENTRADA = 'acesso_via';

    /** `properties.via` da entrada pelo cookie do "manter conectado". */
    public const VIA_LEMBRAR_ME = 'lembrar_me';

    public static function entrou(Login $evento): void
    {
        if (! $evento->user instanceof Usuario) {
            return;
        }

        activity('acessos')
            ->performedOn($evento->user)
            ->causedBy($evento->user)
            ->withProperties([
                'via' => self::via($evento),
                'lembrar_me' => (bool) $evento->remember,
            ])
            ->log(DescricaoAtividade::Entrou->value);
    }

    /**
     * Como entrou: pelo cookie do "manter conectado" (o guard revive a sessao e dispara o
     * mesmo evento, sem senha), pela senha e o codigo do 2FA, ou so pela senha.
     */
    private static function via(Login $evento): string
    {
        $guard = Auth::guard($evento->guard);

        if ($guard instanceof SessionGuard && $guard->viaRemember()) {
            return self::VIA_LEMBRAR_ME;
        }

        return request()->attributes->get(self::VIA_DA_ENTRADA) === 'senha+2fa' ? 'senha+2fa' : 'senha';
    }

    public static function saiu(Logout $evento): void
    {
        if (! $evento->user instanceof Usuario) {
            return;
        }

        activity('acessos')->performedOn($evento->user)->causedBy($evento->user)->log(DescricaoAtividade::Saiu->value);
    }

    public static function redefiniuASenha(PasswordReset $evento): void
    {
        if (! $evento->user instanceof Usuario) {
            return;
        }

        activity('acessos')->performedOn($evento->user)->causedBy($evento->user)->log(DescricaoAtividade::RedefiniuASenha->value);
    }

    public static function confirmouOEmail(Verified $evento): void
    {
        if (! $evento->user instanceof Usuario) {
            return;
        }

        activity('acessos')->performedOn($evento->user)->causedBy($evento->user)->log(DescricaoAtividade::ConfirmouOEmail->value);
    }

    /**
     * Troca de senha de quem ja esta logado (Meu Perfil ou edicao de usuario): so o FATO. A
     * propria senha e rotina; a de outra pessoa vira ponto de atencao.
     */
    public static function senhaAlterada(Usuario $dono, ?Usuario $quem, ?MotivoTrocaDeSenha $motivo = null): void
    {
        $propria = $quem === null || $quem->is($dono);

        // A troca obrigatoria (pedido do Admin ou prazo vencido) leva o motivo; a voluntaria, nada.
        activity('acessos')
            ->performedOn($dono)
            ->causedBy($quem ?? $dono)
            ->withProperties($motivo !== null ? ['motivo' => $motivo->value] : [])
            ->log(($propria ? DescricaoAtividade::AlterouAPropriaSenha : DescricaoAtividade::SenhaRedefinidaPorOutraPessoa)->value);
    }

    /** Tentativa que nao entrou: sem causer (ninguem se autenticou), com o usuario como alvo. */
    public static function tentativa(Usuario $usuario, DescricaoAtividade $tentativa): void
    {
        if (! $tentativa->ehTentativaDeEntrada()) {
            throw new \InvalidArgumentException("\"{$tentativa->value}\" nao e uma tentativa de entrada.");
        }

        activity('acessos')->performedOn($usuario)->causedByAnonymous()->log($tentativa->value);
    }

    /** E-mail sem conta: so o canal `seguranca`, com um hash (nunca o e-mail em claro). */
    public static function emailInexistente(string $email): void
    {
        Log::channel('seguranca')->warning('Tentativa de entrada com e-mail sem conta', [
            'evento' => 'login.email_inexistente',
            'email_hash' => hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key')),
        ]);
    }
}
