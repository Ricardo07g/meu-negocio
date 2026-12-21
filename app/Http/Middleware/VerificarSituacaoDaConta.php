<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfirmacaoDeIdentidade, EncerramentoDeSessao, SuspensaoDeConta};
use Closure;
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\Modo;
use Symfony\Component\HttpFoundation\Response;

/**
 * Derruba na proxima requisicao a sessao de quem foi desativado, suspenso ou bloqueado
 * por erros no codigo depois de logar — o login so confere isso na entrada (o bloqueio
 * e da conta: cai toda sessao aberta antes dele, em qualquer navegador, mesmo a que so
 * volta depois do fim). E, quando o risco da sessao exigiu
 * a confirmacao de identidade (GuardaBot fase B), leva a pessoa para a tela antes de
 * qualquer outra rota da area logada.
 */
class VerificarSituacaoDaConta
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
        private EncerramentoDeSessao $encerramento,
        private BloqueioDeConta $bloqueio,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario === null) {
            return $next($request);
        }

        if (! $usuario->ativo || $usuario->estaSuspenso()) {
            return $this->encerramento->encerrar($request, $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : 'Sua conta está desativada.');
        }

        if ($usuario->estaBloqueado()) {
            return $this->encerramento->encerrar($request, $this->bloqueio->mensagem($usuario));
        }

        // Bloqueio ja terminado, mas a sessao e de antes dele (nao fez requisicao nenhuma durante):
        // o bloqueio derrubou todas as sessoes da conta, inclusive esta.
        if ($this->bloqueio->sessaoAnteriorAoBloqueio($request, $usuario)) {
            return $this->encerramento->encerrar($request, BloqueioDeConta::MENSAGEM_SESSAO_ANTERIOR);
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
}
