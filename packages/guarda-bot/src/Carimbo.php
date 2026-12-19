<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Contracts\Encryption\{DecryptException, StringEncrypter};
use Illuminate\Http\Request;

/**
 * Valor do campo de tempo da armadilha: hora de emissao (ms) + vinculo com a
 * sessao, criptografados ("{ms}|{vinculo}").
 *
 * O vinculo usa o token CSRF da sessao (nao o id), que sobrevive ao
 * `session()->regenerate()` do login. Sem sessao, o vinculo e vazio dos dois
 * lados.
 */
final class Carimbo
{
    public function __construct(private readonly StringEncrypter $encrypter) {}

    public function gerar(?int $emitidoEmMs = null, ?string $tokenDaSessao = null): string
    {
        $token = $tokenDaSessao ?? $this->tokenDaRequisicao(request());

        return $this->encrypter->encryptString(
            ($emitidoEmMs ?? now()->getTimestampMs()).'|'.self::vinculo($token),
        );
    }

    public function ler(mixed $valor, Request $request): ?LeituraDoCarimbo
    {
        if (! is_string($valor) || $valor === '') {
            return null;
        }

        try {
            $texto = $this->encrypter->decryptString($valor);
        } catch (DecryptException) {
            return null;
        }

        if (preg_match('/^(\d+)\|([0-9a-f]{16})?$/', $texto, $partes) !== 1) {
            return null;
        }

        $emitidoEmMs = (int) $partes[1];
        $validadeMs = (int) config('guarda-bot.armadilha.validade_minutos', 120) * 60000;

        return new LeituraDoCarimbo(
            emitidoEmMs: $emitidoEmMs,
            daMesmaSessao: hash_equals(self::vinculo($this->tokenDaRequisicao($request)), $partes[2] ?? ''),
            vencido: now()->getTimestampMs() - $emitidoEmMs > $validadeMs,
        );
    }

    public static function vinculo(?string $tokenDaSessao): string
    {
        return $tokenDaSessao === null || $tokenDaSessao === ''
            ? ''
            : substr(hash('sha256', $tokenDaSessao), 0, 16);
    }

    private function tokenDaRequisicao(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $token = $request->session()->token();

        return is_string($token) ? $token : null;
    }
}
