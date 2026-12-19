<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Http\Middleware;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Contexto, Decisao, Modo, NivelDeRisco, RegistroDeVeredito, RiscoDaSessao};
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\Detectores\{AgenteDeUsuario, CabecalhosDeNavegador, SinaisDoNavegador};
use Ricardo07g\GuardaBot\Eventos\VerificacaoExigida;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware `guarda-bot.sessao`: avalia a requisicao de quem ja esta logado
 * e alimenta o risco da sessao.
 *
 * - desligado: passa direto.
 * - observar:  registra e soma o risco (marcado como observacao); sempre segue.
 * - ativo:     com risco medio ou alto, pede verificacao; como, quem decide e a
 *              aplicacao (`RespostaADecisao`). Nunca recusa: sinal de comportamento
 *              sozinho nao tem forca para barrar quem tem sessao.
 */
class AvaliarSessao
{
    public function __construct(
        private readonly AvaliadorDeRisco $avaliador,
        private readonly RiscoDaSessao $risco,
        private readonly RegistroDeVeredito $registro,
        private readonly RespostaADecisao $resposta,
        private readonly Dispatcher $eventos,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $resposta = $this->avaliar($request);

        if ($resposta !== null) {
            return $resposta;
        }

        // O campo do script nao interessa a aplicacao: tira-lo evita que chegue
        // a um `$request->all()`, ao old input ou a um mass assignment.
        $request->request->remove((string) config('guarda-bot.sinais_navegador.campo'));

        return $next($request);
    }

    /**
     * Resposta que interrompe a requisicao, ou null para ela seguir.
     */
    private function avaliar(Request $request): ?Response
    {
        $modo = Modo::de('area_logada.modo');

        if ($modo === Modo::Desligado) {
            return null;
        }

        $veredito = $this->avaliador->avaliar($request, (array) config('guarda-bot.area_logada.detectores', [AgenteDeUsuario::class, CabecalhosDeNavegador::class, SinaisDoNavegador::class]));

        // Requisicao limpa: nem log nem escrita de risco.
        if ($veredito->limpo()) {
            return null;
        }

        $observacao = $modo === Modo::Observar;

        $this->registro->registrar($request, $veredito, $modo, $observacao ? 'observada' : 'avaliada');

        $nivel = $this->risco->registrar($request, $veredito->motivos, $observacao);

        if ($observacao || $nivel === NivelDeRisco::Baixo) {
            return null;
        }

        $resposta = $this->resposta->responder($request, Decisao::ExigirVerificacao, $nivel);

        if ($resposta === null) {
            return null;
        }

        $this->eventos->dispatch(new VerificacaoExigida($nivel, Contexto::de($request), 'sessao', $veredito->motivos));

        return $resposta;
    }
}
