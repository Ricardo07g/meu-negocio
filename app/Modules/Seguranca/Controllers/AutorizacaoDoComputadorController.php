<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\View\View;

/**
 * Tela de pedido de autorizacao do computador (spec 2026-12-22, 8.5): para onde a barreira
 * `exigir.computador.autorizado` manda quem nao tem autorizacao valida neste navegador.
 */
class AutorizacaoDoComputadorController extends Controller
{
    public function __construct(private readonly ComputadorAutorizado $computador) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        if (! $this->computador->exigido($usuario) || $this->computador->autorizacaoValida($usuario, $request) !== null) {
            return redirect()->intended(route('dashboard'));
        }

        return view('seguranca::computador-autorizacao', ['usuario' => $usuario]);
    }
}
