<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\SuspensaoDeConta;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Derruba na proxima requisicao a sessao de quem foi desativado ou suspenso depois
 * de logar — o login so confere isso na entrada.
 */
class VerificarSituacaoDaConta
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario === null || ($usuario->ativo && ! $usuario->estaSuspenso())) {
            return $next($request);
        }

        $mensagem = $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : 'Sua conta está desativada.';

        Auth::guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => $mensagem], 401);
        }

        return redirect()->route('login')->withErrors(['email' => $mensagem]);
    }
}
