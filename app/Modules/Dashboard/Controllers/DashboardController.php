<?php

declare(strict_types=1);

namespace App\Modules\Dashboard\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dashboard\Services\DashboardService;
use App\Modules\Dashboard\Support\{AtalhosDoPainel, BlocosDoPainel};
use App\Support\PlanoVigente;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\View\View;

class DashboardController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private DashboardService $service,
    ) {}

    /**
     * Sem `authorize`: o painel e o destino do login e de `/`, e todo perfil entra nele. O que muda
     * por perfil sao os blocos (`BlocosDoPainel`) e os atalhos — cada um com a permissao da tela de
     * onde vem.
     */
    public function index(Request $request): View|RedirectResponse
    {
        try {
            $usuario = $request->user();
            $plano = PlanoVigente::resolver();

            return view('dashboard::dashboard', [
                ...$this->service->indicadores(BlocosDoPainel::para($usuario, $plano)),
                'atalhos' => AtalhosDoPainel::para($usuario, $plano),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar dashboard');
        }
    }
}
