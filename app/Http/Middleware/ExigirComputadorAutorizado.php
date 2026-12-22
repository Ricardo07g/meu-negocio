<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Computador autorizado (ADR-0035, spec 2026-12-22, 8.4): com o item ligado na rede, quem nao tem
 * autorizacao valida NESTE navegador so alcanca a tela de pedido (grupo proprio de rotas, fora
 * desta barreira) e sair. Vale para todos, inclusive o Admin. Roda depois do `verificar.rede` e
 * ANTES do `exigir.troca.senha` e do `exigir.2fa`: num computador nao aprovado nao se troca senha
 * nem se configura 2FA.
 *
 * Pagina: guarda o destino (GET) e manda para a tela de pedido; aprovado, a pessoa segue para onde
 * ia. JSON: 403 com a mensagem e o endereco, mais o cabecalho `X-Computador-Autorizado` — o
 * `MN.pedirConfirmacaoSeNecessario` (public/js/mn-admin.js) le o cabecalho e leva a pessoa a tela.
 * Revogar ou mudar o prazo derruba o uso na proxima requisicao: nada a apagar no navegador.
 */
class ExigirComputadorAutorizado
{
    public const MENSAGEM = 'Este computador ainda não foi liberado para você. Peça a autorização para continuar.';

    /** Lido pelo JS das telas (o 403 da barreira nao se confunde com outro 403). */
    public const CABECALHO = 'X-Computador-Autorizado';

    public function __construct(private readonly ComputadorAutorizado $computador) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (
            $usuario instanceof Usuario
            // `identidade.*` passa: a confirmacao exigida por risco (`verificar.conta`, antes daqui)
            // vem primeiro; sem isso as duas telas se mandariam uma para a outra sem fim.
            && ! $request->routeIs('identidade.*')
            && $this->computador->exigido($usuario)
            && $this->computador->autorizacaoValida($usuario, $request) === null
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => self::MENSAGEM,
                    'computador_autorizado' => true,
                    'computador_url' => route('computador.autorizacao'),
                ], 403, [self::CABECALHO => '1']);
            }

            if ($request->isMethod('GET')) {
                redirect()->setIntendedUrl($request->fullUrl());
            }

            return redirect()->route('computador.autorizacao');
        }

        return $next($request);
    }
}
