<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Encerra a sessao de quem nao pode mais estar logado (conta suspensa ou desativada) e
 * responde com a mensagem generica: tela -> login com o aviso; JSON -> 401. Uma resposta so
 * para o `verificar.conta` e para a resposta do app ao GuardaBot (a requisicao que suspendeu).
 */
class EncerramentoDeSessao
{
    public function encerrar(Request $request, string $mensagem): Response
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
