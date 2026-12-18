<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Da a cada requisicao um id proprio e o poe no Context: toda linha de log escrita
 * durante ela (e em jobs que ela despache) sai com `request_id`, e o mesmo valor volta
 * no cabecalho `X-Request-Id` para quem precisar correlacionar um relato com o log.
 *
 * O id e SEMPRE gerado aqui; um `X-Request-Id` enviado pelo cliente e ignorado (senao
 * qualquer um poderia forjar ou poluir a correlacao dos logs).
 *
 * Fica no topo da pilha global (aplicado depois do CabecalhosSeguranca no `prepend`,
 * logo mais externo): ate a resposta de erro de uma URL malformada leva o id.
 */
class IdentificarRequisicao
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid();

        Context::add('request_id', $id);

        $resposta = $next($request);
        $resposta->headers->set('X-Request-Id', $id);

        return $resposta;
    }
}
