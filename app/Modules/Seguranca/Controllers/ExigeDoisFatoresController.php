<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Routing\Route;
use Illuminate\View\View;

/**
 * Tela de quem foi barrado porque a rede pede "so o codigo do app" naquela acao e a pessoa ainda
 * nao configurou a verificacao em duas etapas (`confirmar.identidade` com parte, `exportar.exige.2fa`
 * — ADR-0038). Serve a qualquer perfil.
 */
class ExigeDoisFatoresController extends Controller
{
    use TratamentoErros;

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            return view('seguranca::exige-2fa', [
                'voltar' => $this->paginaAnterior($request),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a tela');
        }
    }

    /** So uma pagina do proprio site (o Referer pode vir de fora); sem ela, o painel. */
    private function paginaAnterior(Request $request): string
    {
        $painel = route('dashboard');
        $anterior = url()->previous($painel);

        return parse_url($anterior, PHP_URL_HOST) === $request->getHost()
            && $anterior !== $request->fullUrl()
            && ! $this->ehRotaComBarreira($anterior)
            ? $anterior
            : $painel;
    }

    /** Voltar a acao barrada so repetiria o bloqueio: a rota com a barreira nao serve de destino. */
    private function ehRotaComBarreira(string $url): bool
    {
        try {
            $rota = app('router')->getRoutes()->match(Request::create($url, 'GET'));
        } catch (\Throwable) {
            // GET sem rota (ex.: pagina so de POST): tenta o mesmo caminho por qualquer verbo.
            $rota = $this->rotaPorQualquerVerbo($url);
        }

        if ($rota === null) {
            return false;
        }

        foreach ($rota->gatherMiddleware() as $middleware) {
            if ($middleware === 'exportar.exige.2fa' || (is_string($middleware) && str_starts_with($middleware, 'confirmar.identidade'))) {
                return true;
            }
        }

        return false;
    }

    private function rotaPorQualquerVerbo(string $url): ?Route
    {
        foreach (['POST', 'DELETE', 'PUT', 'PATCH'] as $verbo) {
            try {
                return app('router')->getRoutes()->match(Request::create($url, $verbo));
            } catch (\Throwable) {
                // Sem rota neste verbo: tenta o proximo. Nenhum casou = nao tem a barreira, e o
                // Voltar usa a pagina anterior normalmente.
                continue;
            }
        }

        return null;
    }
}
