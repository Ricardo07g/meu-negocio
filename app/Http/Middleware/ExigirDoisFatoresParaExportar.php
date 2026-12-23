<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ModoExportacao, ParteDaConfirmacao};
use App\Modules\Seguranca\Services\{ConfirmacaoDeIdentidade, PoliticaDeConfirmacao};
use App\Modules\Seguranca\Support\PasseDeDownload;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exportacoes com "so o codigo do app" (item "Confirmacao de identidade", ADR-0038, antes o 2FA
 * para exportar do ADR-0030): age so quando a rede marcou a parte Exportacoes com esse metodo. Quem
 * nao tem o 2FA nao exporta (tela que leva a configurar; JSON: 403) e quem tem passa conforme o modo
 * da exportacao (`redes.confirmacao_exportacao_modo`). Fica antes do `confirmar.identidade:exportacoes`.
 *
 * - **Uma confirmacao vale pelo tempo** (`Janela`, padrao): exige a janela aberta por segundo fator
 *   — codigo do app ou de recuperacao, nunca a senha.
 * - **Um codigo a cada arquivo** (`CadaDownload`): os downloads (`PasseDeDownload::ROTAS`) so passam
 *   com a passagem de uso unico presa a URL exata; a janela nao vale para eles. Pedir o extrato nao
 *   entrega arquivo: segue so o `confirmar.identidade`.
 *
 * Nao consulta `CONFIRMACAO_IDENTIDADE_MODO`: e politica que a propria rede escolheu.
 */
class ExigirDoisFatoresParaExportar
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
        private PasseDeDownload $passe,
        private PoliticaDeConfirmacao $politica,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $rede = $usuario?->rede;

        if ($usuario === null
            || ! $this->politica->exige($rede, ParteDaConfirmacao::Exportacoes)
            || $this->politica->metodo($rede) !== MetodoDeConfirmacao::SoCodigo) {
            return $next($request);
        }

        if (! $usuario->temDoisFatoresAtivo()) {
            return $this->confirmacao->explicarQueFaltaO2fa($request);
        }

        if ($rede->confirmacao_exportacao_modo === ModoExportacao::CadaDownload) {
            return $this->aCadaDownload($request, $next);
        }

        return $this->confirmacao->validaPorSegundoFator($request)
            ? $next($request)
            : $this->confirmacao->pedir($request);
    }

    private function aCadaDownload(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(...PasseDeDownload::ROTAS)) {
            return $next($request);
        }

        // Confirmacao exigida por risco: a passagem fica guardada, e a pessoa confirma de novo.
        if (! $this->confirmacao->exigida($request) && $this->passe->consumir($request)) {
            return $next($request);
        }

        // Nesta ordem: `pedir()` descarta o pedido de download anterior; o deste vem depois.
        $resposta = $this->confirmacao->pedir($request);
        $this->passe->pedir($request);

        return $resposta;
    }
}
