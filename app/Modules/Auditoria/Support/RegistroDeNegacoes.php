<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, RateLimiter};
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Acao negada na trilha (log `acessos`): usuario LOGADO que recebe 403 de uma Policy/Gate
 * (`AuthorizationException`, que o Handler converte em `HttpException` 403 com a original em
 * `getPrevious()`). Negacao nao e navegacao: e tentativa de passar do limite — vale para
 * qualquer metodo HTTP, GET inclusive.
 *
 * Fora: `abort(403)` generico, limite de plano (nao e 403), 404 (registro de outra rede),
 * visitante e usuario sem rede. Grava so a rota e o metodo — NUNCA o payload, a query string
 * ou a mensagem da excecao. Anti-enxurrada: a mesma pessoa + rota + alvo grava uma vez por
 * janela, e cada pessoa no maximo `TETO_POR_HORA` por hora. Falhar ao gravar nunca muda a
 * resposta: o 403 sai igual.
 */
final class RegistroDeNegacoes
{
    public const JANELA_MINUTOS = 10;

    public const TETO_POR_HORA = 30;

    public static function registrar(HttpException $e, Request $request): void
    {
        try {
            // Antes de tocar no guard: resolver o usuario num 404/419 reviveria a sessao pelo
            // cookie do "manter conectado" (e gravaria uma entrada) a partir do callback de erro.
            if ($e->getStatusCode() !== 403 || ! $e->getPrevious() instanceof AuthorizationException) {
                return;
            }

            $usuario = $request->user();

            if (! $usuario instanceof Usuario || ! $usuario->rede_id) {
                return;
            }

            $rota = $request->route();
            $nome = (string) ($rota?->getName() ?? $rota?->uri() ?? '');
            $alvo = self::alvo($request, $usuario);

            $chave = sprintf('auditoria:negacao:%d:%s:%s', $usuario->getKey(), sha1($nome), $alvo === null ? '-' : sha1($alvo::class.'#'.$alvo->getKey()));
            if (! Cache::add($chave.':janela', 1, now()->addMinutes(self::JANELA_MINUTOS))) {
                return;
            }

            $teto = "auditoria:negacao:{$usuario->getKey()}:hora";
            if (RateLimiter::tooManyAttempts($teto, self::TETO_POR_HORA)) {
                return;
            }
            RateLimiter::hit($teto, 3600);

            $logger = activity(CategoriaAuditoria::Acessos->value)
                ->causedBy($usuario)
                ->withProperties(['rota' => $nome, 'metodo' => $request->method()]);

            if ($alvo !== null) {
                $logger->performedOn($alvo);
            }

            $logger->log(DescricaoAtividade::AcaoNegada->value);
        } catch (\Throwable $erro) {
            report($erro);
        }
    }

    /** O primeiro parametro de rota que e um Model ja resolvido e da mesma rede de quem tentou. */
    private static function alvo(Request $request, Usuario $usuario): ?Model
    {
        foreach ($request->route()?->parameters() ?? [] as $parametro) {
            if ($parametro instanceof Model && (int) $parametro->getAttribute('rede_id') === (int) $usuario->rede_id) {
                return $parametro;
            }
        }

        return null;
    }
}
