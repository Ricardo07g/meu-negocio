<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Requests\FiltrarAuditoriaRequest;
use App\Modules\Auditoria\Services\AuditoriaService;
use App\Traits\TratamentoErros;
use Illuminate\Http\{JsonResponse, RedirectResponse};
use Illuminate\View\View;

/**
 * Relatorio diario da auditoria: o que o dono da rede e a equipe fizeram num dia.
 * So o Admin (AtividadePolicy); a rede e sempre a de quem consulta.
 */
class AuditoriaController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private readonly AuditoriaService $service,
        private readonly Narrador $narrador,
    ) {}

    /** JsonResponse: falha num pedido JSON/AJAX sai do `tratarErro` como JSON. */
    public function index(FiltrarAuditoriaRequest $request): View|RedirectResponse|JsonResponse
    {
        $this->authorize('viewAny', Atividade::class);

        try {
            $rede = (int) $request->user()->rede_id;
            $dia = $request->dia();
            $hoje = $request->hoje();
            $filtros = $request->filtros();

            $atividades = $this->service->doDia($rede, $dia, $filtros, $request->cursor())->withQueryString();
            $linhas = $this->narrador->narrar($atividades->items(), $rede);
            $partidas = $this->service->operacoesPartidas($rede, $dia, $filtros, $atividades);
            $resumo = $this->service->resumoDoDia($rede, $dia, $filtros);
            $pontos = $this->narrador->narrarPontos($resumo->pontos, $rede);
            ['pessoas' => $pessoas, 'unidades' => $unidades] = $this->service->opcoesDosFiltros($rede);

            return view('auditoria::index', compact(
                'dia', 'hoje', 'filtros', 'atividades', 'linhas', 'partidas', 'resumo', 'pontos', 'pessoas', 'unidades',
            ));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a auditoria');
        }
    }

    /**
     * Planilha (CSV/XLSX) de um periodo. A rota e os botoes da tela ja existem; a geracao do
     * arquivo chega na etapa da exportacao — ate la, 501 (so para quem pode exportar).
     */
    public function exportar(): never
    {
        $this->authorize('exportar', Atividade::class);

        abort(501, 'A exportação da auditoria ainda não está disponível.');
    }

    /** PDF do dia. Mesmo estado da planilha: rota e botao prontos, arquivo na proxima etapa. */
    public function pdf(): never
    {
        $this->authorize('exportar', Atividade::class);

        abort(501, 'A exportação da auditoria ainda não está disponível.');
    }
}
