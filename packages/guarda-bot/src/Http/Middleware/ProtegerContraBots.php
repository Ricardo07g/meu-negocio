<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Http\Middleware;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Contexto, Modo, RegistroDeVeredito, RiscoDaSessao};
use Ricardo07g\GuardaBot\Eventos\RequisicaoRecusada;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware `guarda-bot`: avalia a requisicao e age conforme o modo.
 *
 * - desligado: passa direto.
 * - observar:  registra o veredito com sinal e deixa passar.
 * - ativo:     registra e bloqueia a partir do limiar.
 *
 * O bloqueio responde como erro de formulario, com mensagem generica: nao
 * revela qual sinal pegou (isso so ensinaria o robo) e nunca devolve senha
 * para a tela.
 */
class ProtegerContraBots
{
    /** Mesma lista que o Laravel usa ao devolver um erro de validacao. */
    public const CAMPOS_SENSIVEIS = ['password', 'password_confirmation', 'current_password'];

    public const CHAVE_ERRO = 'guarda_bot';

    /**
     * Campos que nunca voltam ao formulario no bloqueio: as senhas e os campos
     * do proprio pacote (armadilha e sinais), que a tela renderiza de novo.
     *
     * @return list<string>
     */
    public static function camposForaDoOldInput(): array
    {
        return [
            ...self::CAMPOS_SENSIVEIS,
            (string) config('guarda-bot.armadilha.campo'),
            (string) config('guarda-bot.armadilha.campo_tempo'),
            (string) config('guarda-bot.sinais_navegador.campo'),
        ];
    }

    public function __construct(
        private readonly AvaliadorDeRisco $avaliador,
        private readonly RegistroDeVeredito $registro,
        private readonly RiscoDaSessao $risco,
        private readonly Dispatcher $eventos,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $modo = Modo::atual();

        if ($modo === Modo::Desligado) {
            return $next($request);
        }

        $veredito = $this->avaliador->avaliar($request);
        $bloquear = $modo === Modo::Ativo && $veredito->deveBloquear();

        if (! $veredito->limpo()) {
            $this->registro->registrar($request, $veredito, $modo, $bloquear ? 'bloqueada' : 'permitida');
            // Sem persistir: a sessao de quem ainda nao entrou vira orfa no login.
            $this->risco->registrar($request, $veredito->motivos, $modo === Modo::Observar, persistir: false);
        }

        if ($bloquear) {
            $this->eventos->dispatch(new RequisicaoRecusada($veredito->motivos, Contexto::de($request)));

            return $this->recusar($request);
        }

        // Os campos da armadilha nao interessam a aplicacao: tira-los evita que
        // cheguem a um `$request->all()` ou a um mass assignment.
        $request->request->remove((string) config('guarda-bot.armadilha.campo'));
        $request->request->remove((string) config('guarda-bot.armadilha.campo_tempo'));
        $request->request->remove((string) config('guarda-bot.sinais_navegador.campo'));

        return $next($request);
    }

    private function recusar(Request $request): Response
    {
        $mensagem = (string) config('guarda-bot.mensagem');

        if ($request->expectsJson()) {
            return response()->json(['message' => $mensagem], Response::HTTP_FORBIDDEN);
        }

        return back()
            ->withInput($request->except(self::camposForaDoOldInput()))
            ->withErrors([self::CHAVE_ERRO => $mensagem]);
    }
}
