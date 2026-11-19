<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Events\{Login, Logout, PasswordReset, Verified};
use Illuminate\Support\Facades\Log;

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

    public static function entrou(Login $evento): void
    {
        if (! $evento->user instanceof Usuario) {
            return;
        }

        $via = request()->attributes->get(self::VIA_DA_ENTRADA);

        activity('acessos')
            ->performedOn($evento->user)
            ->causedBy($evento->user)
            ->withProperties([
                'via' => $via === 'senha+2fa' ? 'senha+2fa' : 'senha',
                'lembrar_me' => (bool) $evento->remember,
            ])
            ->log(DescricaoAtividade::Entrou->value);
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
