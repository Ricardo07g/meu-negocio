<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Respostas;

use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Ricardo07g\GuardaBot\Http\Middleware\ProtegerContraBots;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resposta padrao: so a recusa responde; permitir e exigir verificacao deixam
 * a requisicao seguir (quem exige verificacao e a aplicacao, na fase B).
 */
final class RespostaPadrao implements RespostaADecisao
{
    public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
    {
        return $decisao === Decisao::Recusar ? $this->recusar($request) : null;
    }

    /**
     * A recusa em si: usada tambem como piso quando a aplicacao devolve null
     * para `Recusar` (recusar nunca se relaxa).
     */
    public function recusar(Request $request): Response
    {
        $mensagem = (string) config('guarda-bot.mensagem');

        if ($request->expectsJson()) {
            return response()->json(['message' => $mensagem], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if ($request->isMethodSafe()) {
            return response($mensagem, Response::HTTP_TOO_MANY_REQUESTS, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return back()
            ->withInput($request->except(ProtegerContraBots::camposForaDoOldInput()))
            ->withErrors([ProtegerContraBots::CHAVE_ERRO => $mensagem]);
    }
}
