<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Usuario\Models\Usuario;
use App\Support\Sino\PendenciasDoSino;
use Illuminate\Http\{JsonResponse, Request};

/**
 * A consulta de fundo do sino (a cada 15 s, `public/js/mn-admin.js`). Quem nao tem sino recebe 403,
 * sem passar pela Policy: a pagina aberta de quem acabou de perder a permissao nao e uma tentativa
 * de acesso, e nao deve virar "acao negada" na auditoria.
 */
class SinoController extends Controller
{
    public function __invoke(Request $request, PendenciasDoSino $pendencias): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();
        $sino = $pendencias->para($usuario);

        abort_if($sino === null, 403);

        return response()->json([
            'total' => $sino['total'],
            'computadores' => $sino['computadores']['total'] ?? null,
            'descontos_html' => $sino['descontos'] === null ? null : view('partials.sino-descontos', ['descontos' => $sino['descontos']])->render(),
        ]);
    }
}
