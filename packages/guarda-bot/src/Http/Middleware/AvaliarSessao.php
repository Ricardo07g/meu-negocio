<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Http\Middleware;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Contexto, Decisao, Modo, NivelDeRisco, RegistroDeVeredito, RiscoDaSessao};
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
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
        $modo = Modo::de('area_logada.modo');

        if ($modo === Modo::Desligado) {
            return $next($request);
        }

        $veredito = $this->avaliador->avaliar($request, (array) config('guarda-bot.area_logada.detectores', []));

        // Requisicao limpa: nem log nem escrita de risco.
        if ($veredito->limpo()) {
            return $next($request);
        }

        $observacao = $modo === Modo::Observar;

        $this->registro->registrar($request, $veredito, $modo, $observacao ? 'observada' : 'avaliada');

        $nivel = $this->risco->registrar($request, $veredito->motivos, $observacao);

        if ($observacao || $nivel === NivelDeRisco::Baixo) {
            return $next($request);
        }

        $resposta = $this->resposta->responder($request, Decisao::ExigirVerificacao, $nivel);

        if ($resposta === null) {
            return $next($request);
        }

        $this->eventos->dispatch(new VerificacaoExigida($nivel, Contexto::de($request)));

        return $resposta;
    }
}
