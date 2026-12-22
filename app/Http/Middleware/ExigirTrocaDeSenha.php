<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Services\TrocaDeSenha;
use App\Modules\Usuario\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Troca de senha obrigatoria (spec 2026-12-21, 8.3): quem precisa criar uma senha nova — pedido do
 * Admin ou prazo da troca periodica vencido — so alcanca a tela de troca (`senha.trocar*`) ate
 * trocar. Roda depois do `verificar.rede` e ANTES do `exigir.2fa` (que libera `senha.trocar*`):
 * primeiro a senha, depois o 2FA, sem laco.
 *
 * Pagina: guarda o destino e manda para a troca (depois dela, a pessoa segue para onde ia); um
 * `sucesso` em flash vai junto (o Admin que pede "Agora" ve a confirmacao na tela de troca). JSON:
 * 403 com a mensagem e o endereco da troca, mais o cabecalho `X-Troca-Senha` — o
 * `MN.pedirConfirmacaoSeNecessario` (public/js/mn-admin.js) le o cabecalho e leva a pessoa a troca.
 */
class ExigirTrocaDeSenha
{
    public const MENSAGEM = 'Sua senha precisa ser trocada. Crie uma senha nova para continuar.';

    /** Lido pelo JS das telas (o 403 da barreira nao se confunde com outro 403). */
    public const CABECALHO = 'X-Troca-Senha';

    public function __construct(private readonly TrocaDeSenha $trocaDeSenha) {}

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (
            $usuario instanceof Usuario
            // `identidade.*` tambem passa: a confirmacao exigida por risco (`verificar.conta`, antes daqui)
            // vem primeiro; sem isso as duas telas se mandariam uma para a outra sem fim.
            && ! $request->routeIs('senha.trocar', 'senha.trocar.*', 'identidade.*')
            && $this->trocaDeSenha->motivo($usuario) !== null
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => self::MENSAGEM,
                    'troca_senha' => true,
                    'trocar_url' => route('senha.trocar'),
                ], 403, [self::CABECALHO => '1']);
            }

            if ($request->isMethod('GET')) {
                redirect()->setIntendedUrl($request->fullUrl());
            }

            if ($request->hasSession()) {
                $request->session()->keep(['sucesso']);
            }

            return redirect()->route('senha.trocar');
        }

        return $next($request);
    }
}
