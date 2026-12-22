<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rede com `exigir_2fa` ligado (ADR-0022): quem ainda nao configurou o 2FA so
 * alcanca o proprio perfil — onde configura — e a confirmacao de identidade (sem laco) — ate ativar. Roda depois do
 * `verificar.rede`, entao a rede ja existe e esta ativa.
 */
class ExigirDoisFatores
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (
            $usuario !== null
            && $usuario->rede?->exigir_2fa
            && ! $usuario->temDoisFatoresAtivo()
            // `senha.trocar*`: a troca de senha obrigatoria vem antes (exigir.troca.senha) — sem laco.
            && ! $request->routeIs('perfil.*', 'identidade.*', 'senha.trocar', 'senha.trocar.*')
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Sua rede exige a verificação em duas etapas. Configure-a no Meu Perfil para continuar.',
                ], 403);
            }

            // Sem flash de erro: regra da empresa nao e erro, e o flash virava faixa amarela + janela
            // vermelha "Erro" em cima do aviso da aba Seguranca — a mesma frase tres vezes. Quem
            // explica e o aviso da aba (`_dois-fatores`), ao lado do botao de configurar.
            return redirect()->route('perfil.index', ['aba' => 'seguranca']);
        }

        return $next($request);
    }
}
