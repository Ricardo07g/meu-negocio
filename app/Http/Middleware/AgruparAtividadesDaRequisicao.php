<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Spatie\Activitylog\Facades\LogBatch;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uma operacao = um lote na trilha de auditoria: tudo que um request de ESCRITA grava
 * compartilha o mesmo `batch_uuid`. Leitura (GET/HEAD/OPTIONS) nao abre lote.
 *
 * O `withinBatch` do Spatie nao fecha o lote se a acao lanca excecao; aqui o fechamento vai
 * num `finally` para o request seguinte (mesmo worker) nao herdar o uuid. Um lote que ja
 * estava aberto (de quem chamou) nao e substituido nem fechado por este middleware.
 */
class AgruparAtividadesDaRequisicao
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || LogBatch::isOpen()) {
            return $next($request);
        }

        LogBatch::startBatch();

        try {
            return $next($request);
        } finally {
            LogBatch::endBatch();
        }
    }
}
