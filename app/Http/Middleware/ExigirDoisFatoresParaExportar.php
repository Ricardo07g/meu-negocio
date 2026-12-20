<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificacao em duas etapas para exportar (`redes.exigir_2fa_exportar`): com a exigencia
 * ligada, quem nao tem o 2FA nao exporta (tela que leva a configurar; JSON: 403) e quem tem
 * precisa de uma confirmacao de identidade aberta por segundo fator — codigo do app ou de
 * recuperacao, nunca a senha. Fica antes do `confirmar.identidade` nas quatro exportacoes.
 *
 * Nao consulta `CONFIRMACAO_IDENTIDADE_MODO`: o modo desliga a confirmacao das rotas criticas,
 * nao uma politica que a propria rede escolheu (senao a tela diria "pede o codigo" e nao pediria).
 * Coluna desligada: segue, e o `confirmar.identidade` decide como sempre.
 */
class ExigirDoisFatoresParaExportar
{
    public const MENSAGEM = 'Sua rede exige a verificação em duas etapas para exportar.';

    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario === null || ! $usuario->rede?->exigir_2fa_exportar) {
            return $next($request);
        }

        if (! $usuario->temDoisFatoresAtivo()) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MENSAGEM], 403)
                : redirect()->route('seguranca.exportacao-exige-2fa');
        }

        return $this->confirmacao->validaPorSegundoFator($request)
            ? $next($request)
            : $this->confirmacao->pedir($request);
    }
}
