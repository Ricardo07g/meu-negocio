<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SessaoQueNaoGrava;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\{SessionManager, Store};
use Symfony\Component\HttpFoundation\Response;

/**
 * Para a consulta de fundo que a pagina repete sozinha (sino, espera do desconto): le a sessao e nao
 * grava nada nela. O Laravel regrava a sessao INTEIRA no fim de cada requisicao, e a consulta pode
 * cruzar com um envio da pessoa: quem manda no que fica gravado e o envio. O cookie da sessao tambem
 * nao volta na resposta, pelo mesmo motivo.
 *
 * Tem de rodar por FORA do `StartSession`, que e quem grava (ver a prioridade em `bootstrap/app.php`).
 */
class SessaoSomenteLeitura
{
    public function __construct(private SessionManager $sessoes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $sessao = $this->sessoes->driver();

        if (! $sessao instanceof Store) {
            return $next($request);
        }

        $armazem = $sessao->getHandler();
        $sessao->setHandler(new SessaoQueNaoGrava($armazem));

        try {
            $resposta = $next($request);
        } finally {
            $sessao->setHandler($armazem);
        }

        $config = $this->sessoes->getSessionConfig();
        $resposta->headers->removeCookie($sessao->getName(), $config['path'] ?? '/', $config['domain'] ?? null);

        return $resposta;
    }
}
