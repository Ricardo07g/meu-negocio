<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Ricardo07g\GuardaBot\{Contexto, Decisao, Modo, NivelDeRisco, RiscoDaSessao};
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\Eventos\{RequisicaoRecusada, VerificacaoExigida, VolumeExcedido};
use Ricardo07g\GuardaBot\Respostas\RespostaPadrao;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Middleware `guarda-bot.volume:{balde},{limite_suave},{limite_duro},{janela_segundos=60}`.
 *
 * Conta os acessos a dados sensiveis por usuario (ou sessao, ou IP) numa janela
 * (OWASP OAT-011, scraping). Passou do suave: risco medio. Passou do duro:
 * risco alto e, em modo `ativo`, recusa. Cada limite emite o sinal uma unica
 * vez, no cruzamento. Falha de cache nunca derruba a requisicao.
 */
class LimitarVolume
{
    public function __construct(
        private readonly Factory $cache,
        private readonly Dispatcher $eventos,
        private readonly RiscoDaSessao $risco,
        private readonly RespostaADecisao $resposta,
    ) {}

    public function handle(Request $request, Closure $next, string $balde, string $limiteSuave, string $limiteDuro, string $janela = '60'): Response
    {
        $modo = Modo::de('volume.modo');

        if ($modo === Modo::Desligado) {
            return $next($request);
        }

        [$suave, $duro, $segundos] = $this->parametros($balde, $limiteSuave, $limiteDuro, $janela);
        $pesoSuave = $this->peso('volume_suave', 40);
        $pesoDuro = $this->peso('volume_duro', 100);

        $contagem = $this->contar($request, $balde, $segundos);

        if ($contagem === null) {
            return $next($request);
        }

        $contexto = Contexto::de($request);
        $observacao = $modo === Modo::Observar;

        if ($contagem === $suave + 1) {
            $this->sinalizar($request, $balde, $contagem, $suave, NivelDeRisco::Medio, 'volume_suave', $pesoSuave, $contexto, $observacao);
        }

        if ($contagem === $duro + 1) {
            $this->sinalizar($request, $balde, $contagem, $duro, NivelDeRisco::Alto, 'volume_duro', $pesoDuro, $contexto, $observacao);
        }

        if ($observacao || $contagem <= $suave) {
            return $next($request);
        }

        if ($contagem > $duro) {
            $this->eventos->dispatch(new RequisicaoRecusada(['volume_duro' => $pesoDuro], $contexto));

            return $this->resposta->responder($request, Decisao::Recusar, NivelDeRisco::Alto)
                ?? (new RespostaPadrao)->recusar($request);
        }

        $resposta = $this->resposta->responder($request, Decisao::ExigirVerificacao, NivelDeRisco::Medio);

        if ($resposta !== null) {
            $this->eventos->dispatch(new VerificacaoExigida(NivelDeRisco::Medio, $contexto));

            return $resposta;
        }

        return $next($request);
    }

    /**
     * @return array{int, int, int} suave, duro, janela em segundos
     */
    private function parametros(string $balde, string $limiteSuave, string $limiteDuro, string $janela): array
    {
        $inteiro = static fn (string $valor): int|false => filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $suave = $inteiro($limiteSuave);
        $duro = $inteiro($limiteDuro);
        $segundos = $inteiro($janela);

        if (trim($balde) === '' || $suave === false || $duro === false || $segundos === false || $duro < $suave) {
            throw new InvalidArgumentException(
                'Middleware guarda-bot.volume mal configurado: use {balde},{limite_suave},{limite_duro},{janela_segundos} '
                .'com balde nao vazio, inteiros positivos e limite_duro >= limite_suave.'
            );
        }

        return [$suave, $duro, $segundos];
    }

    private function peso(string $motivo, int $padrao): int
    {
        return (int) config("guarda-bot.pesos.{$motivo}", $padrao);
    }

    private function sinalizar(Request $request, string $balde, int $contagem, int $limite, NivelDeRisco $nivel, string $motivo, int $peso, Contexto $contexto, bool $observacao): void
    {
        $this->eventos->dispatch(new VolumeExcedido($balde, $contagem, $limite, $nivel, $contexto, $observacao));

        // Em observar o peso e 0: o volume nunca sobe o risco da sessao.
        $this->risco->registrar($request, [$motivo => $observacao ? 0 : $peso], $observacao);
    }

    /**
     * Soma o acesso na janela. Null quando o cache falha (a requisicao segue).
     */
    private function contar(Request $request, string $balde, int $janela): ?int
    {
        try {
            $nome = config('guarda-bot.cache_store');
            $limitador = new RateLimiter($this->cache->store(is_string($nome) && $nome !== '' ? $nome : null));

            return $limitador->hit("guarda-bot:volume:{$balde}:{$this->identidade($request)}", $janela);
        } catch (Throwable $e) {
            Log::warning('GuardaBot: cache indisponivel, volume de acesso nao contado.', [
                'excecao' => $e::class,
                'balde' => $balde,
            ]);

            return null;
        }
    }

    private function identidade(Request $request): string
    {
        $usuario = $request->user()?->getAuthIdentifier();

        if ($usuario !== null) {
            return 'u:'.$usuario;
        }

        // So vale a sessao que o cliente realmente carregou: sem cookie (ou com
        // um cookie que nao e a sessao em uso) o `web` abre uma sessao nova a
        // cada requisicao e ela nunca seria contada.
        $cookie = (string) config('session.cookie');
        $sessao = Contexto::de($request)->sessao;

        if ($sessao !== null && $cookie !== '' && $request->cookies->get($cookie) === $request->session()->getId()) {
            return 's:'.$sessao;
        }

        return 'ip:'.substr(hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 0, 32);
    }
}
