<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rota critica: pede "confirme que e voce" (GuardaBot parte 2, fase B). Com um
 * parametro (`confirmar.identidade:email`), so exige quando o campo do request
 * difere do valor atual do usuario — editar sem mudar o e-mail nao incomoda.
 *
 * `voltar` e palavra reservada, nao campo (`confirmar.identidade:voltar`): a rota e um
 * download e, depois de confirmar, a pessoa volta para a pagina anterior para repetir
 * (ConfirmacaoDeIdentidade::VOLTAR, lida da rota em guardarDestino).
 */
class ConfirmarIdentidade
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    public function handle(Request $request, Closure $next, ?string $campo = null): Response
    {
        if ($this->desligado() || $this->confirmacao->valida($request)) {
            return $next($request);
        }

        if ($campo !== null && $campo !== ConfirmacaoDeIdentidade::VOLTAR && ! $this->campoMudou($request, $campo)) {
            return $next($request);
        }

        return $this->confirmacao->pedir($request);
    }

    /**
     * So `desligado` (sem diferenciar maiuscula, espacos nas pontas ignorados) desliga. Qualquer
     * outro valor vale como o padrao `ativo`: um erro de digitacao na variavel nunca abre as
     * rotas criticas.
     */
    private function desligado(): bool
    {
        return strtolower(trim((string) config('seguranca.confirmacao_identidade.modo'))) === 'desligado';
    }

    private function campoMudou(Request $request, string $campo): bool
    {
        $atual = $request->user()?->getAttribute($campo);

        return mb_strtolower(trim((string) $request->input($campo))) !== mb_strtolower(trim((string) $atual));
    }
}
