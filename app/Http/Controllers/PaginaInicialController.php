<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Tenant\Models\Plano;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Pagina inicial publica (spec 2026-12-23, secao 6). Quem esta logado vai direto ao painel.
 *
 * Preco e numero de pessoas dos planos vem da tabela `planos`, para a pagina nao desmentir o
 * sistema. Sem os dois planos (banco recem-criado, seed faltando), a secao de planos e a pergunta
 * "Quantas pessoas podem usar?" somem: a pagina continua no ar, sem inventar numero.
 */
class PaginaInicialController extends Controller
{
    public function __invoke(): View|RedirectResponse
    {
        if (auth()->check()) {
            return redirect()->route('dashboard');
        }

        return view('landing', ['planos' => $this->planos()]);
    }

    /** @return Collection<string, Plano> */
    private function planos(): Collection
    {
        try {
            $planos = Plano::query()->whereIn('slug', [Plano::GRATIS, Plano::PRO])->get()->keyBy('slug');
        } catch (QueryException $e) {
            Log::warning('Pagina inicial sem a tabela de planos', ['exception' => $e::class]);

            return collect();
        }

        return $planos->has(Plano::GRATIS) && $planos->has(Plano::PRO) ? $planos : collect();
    }
}
