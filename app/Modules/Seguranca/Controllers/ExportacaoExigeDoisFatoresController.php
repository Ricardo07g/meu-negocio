<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Routing\Route;
use Illuminate\View\View;

/**
 * Tela de quem foi barrado ao exportar porque a rede exige a verificacao em duas etapas e a
 * pessoa ainda nao a configurou (middleware `exportar.exige.2fa`). Serve a qualquer perfil.
 */
class ExportacaoExigeDoisFatoresController extends Controller
{
    use TratamentoErros;

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            return view('seguranca::exportacao-exige-2fa', [
                'voltar' => $this->paginaAnterior($request),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a tela de exportação');
        }
    }

    /** So uma pagina do proprio site (o Referer pode vir de fora); sem ela, o painel. */
    private function paginaAnterior(Request $request): string
    {
        $painel = route('dashboard');
        $anterior = url()->previous($painel);

        return parse_url($anterior, PHP_URL_HOST) === $request->getHost()
            && $anterior !== $request->fullUrl()
            && ! $this->ehRotaDeExportacao($anterior)
            ? $anterior
            : $painel;
    }

    /** Voltar ao download barrado so repetiria o bloqueio: a rota com a barreira nao serve de destino. */
    private function ehRotaDeExportacao(string $url): bool
    {
        try {
            $rota = app('router')->getRoutes()->match(Request::create($url, 'GET'));
        } catch (\Throwable) {
            // GET sem rota (ex.: pagina so de POST): tenta o mesmo caminho por qualquer verbo.
            $rota = $this->rotaPorQualquerVerbo($url);
        }

        return $rota !== null && in_array('exportar.exige.2fa', $rota->gatherMiddleware(), true);
    }

    private function rotaPorQualquerVerbo(string $url): ?Route
    {
        foreach (['POST', 'DELETE', 'PUT', 'PATCH'] as $verbo) {
            try {
                return app('router')->getRoutes()->match(Request::create($url, $verbo));
            } catch (\Throwable) {
                // Sem rota neste verbo: tenta o proximo. Nenhum casou = nao e exportacao, e o
                // Voltar usa a pagina anterior normalmente.
                continue;
            }
        }

        return null;
    }
}
