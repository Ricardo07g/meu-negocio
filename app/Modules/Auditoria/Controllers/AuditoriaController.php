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
            $filtros = $request->filtros();

            $atividades = $this->service->doDia($rede, $dia, $filtros, $request->cursor())->withQueryString();
            $linhas = $this->narrador->narrar($atividades->items(), $rede);
            $resumo = $this->service->resumoDoDia($rede, $dia, $filtros);

            return view('auditoria::index', compact('dia', 'filtros', 'atividades', 'linhas', 'resumo'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a auditoria');
        }
    }
}
