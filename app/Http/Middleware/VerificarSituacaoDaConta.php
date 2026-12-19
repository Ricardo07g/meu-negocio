<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\{ConfirmacaoDeIdentidade, SuspensaoDeConta};
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Ricardo07g\GuardaBot\Modo;
use Symfony\Component\HttpFoundation\Response;

/**
 * Derruba na proxima requisicao a sessao de quem foi desativado ou suspenso depois
 * de logar — o login so confere isso na entrada. E, quando o risco da sessao exigiu
 * a confirmacao de identidade (GuardaBot fase B), leva a pessoa para a tela antes de
 * qualquer outra rota da area logada.
 */
class VerificarSituacaoDaConta
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario === null) {
            return $next($request);
        }

        if (! $usuario->ativo || $usuario->estaSuspenso()) {
            return $this->derrubar($request, $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : 'Sua conta está desativada.');
        }

        if ($this->confirmacaoExigida($request)) {
            return $this->confirmacao->pedir($request);
        }

        return $next($request);
    }

    /**
     * A marca so nasce com a area logada em `ativo`; se o modo sair do ativo (ex.: falso
     * positivo em producao), quem ja estava marcado volta a navegar. Enquanto exigida,
     * `valida()` e sempre falsa: so a confirmacao na tela tira a marca.
     */
    private function confirmacaoExigida(Request $request): bool
    {
        return Modo::de('area_logada.modo') === Modo::Ativo
            && $request->hasSession()
            && ! $this->confirmacao->rotaLivre($request)
            && $this->confirmacao->exigida($request);
    }

    private function derrubar(Request $request, string $mensagem): Response
    {
        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => $mensagem], 401);
        }

        return redirect()->route('login')->withErrors(['email' => $mensagem]);
    }
}
