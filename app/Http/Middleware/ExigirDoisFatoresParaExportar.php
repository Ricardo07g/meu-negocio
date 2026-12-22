<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Enums\ModoExportacao;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Seguranca\Support\PasseDeDownload;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificacao em duas etapas para exportar (`redes.confirmacao_ligada`, ADR-0038): com a exigencia
 * ligada, quem nao tem o 2FA nao exporta (tela que leva a configurar; JSON: 403) e quem tem
 * passa conforme o modo da rede (`redes.confirmacao_exportacao_modo`). Fica antes do
 * `confirmar.identidade` nas quatro exportacoes.
 *
 * - **Uma vez a cada 15 minutos** (`Janela`, padrao): exige a janela de confirmacao aberta por
 *   segundo fator — codigo do app ou de recuperacao, nunca a senha.
 * - **A cada download** (`CadaDownload`): os downloads (`PasseDeDownload::ROTAS`) so passam com a
 *   passagem de uso unico presa a URL exata; a janela de 15 min nao vale para eles. Pedir o
 *   extrato nao entrega arquivo: segue so o `confirmar.identidade`, como com o item desligado.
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
        private PasseDeDownload $passe,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $rede = $usuario?->rede;

        if ($usuario === null || ! $rede?->confirmacao_ligada) {
            return $next($request);
        }

        if (! $usuario->temDoisFatoresAtivo()) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MENSAGEM], 403)
                : redirect()->route('seguranca.exportacao-exige-2fa');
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
