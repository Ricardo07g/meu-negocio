<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Requests\{ExportarAuditoriaRequest, ExportarPdfAuditoriaRequest, FiltrarAuditoriaRequest, RecorteAuditoriaRequest};
use App\Modules\Auditoria\Services\{AuditoriaService, ExportacaoAuditoriaService};
use App\Traits\TratamentoErros;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\{JsonResponse, RedirectResponse, Response};
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Relatorio diario da auditoria: o que o dono da rede e a equipe fizeram num dia — na tela,
 * numa planilha de um periodo ou no PDF do dia. So o Admin (AtividadePolicy); a rede e sempre
 * a de quem consulta.
 */
class AuditoriaController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private readonly AuditoriaService $service,
        private readonly Narrador $narrador,
        private readonly ExportacaoAuditoriaService $exportacao,
    ) {}

    /** JsonResponse: falha num pedido JSON/AJAX sai do `tratarErro` como JSON. */
    public function index(FiltrarAuditoriaRequest $request): View|RedirectResponse|JsonResponse
    {
        $this->authorize('viewAny', Atividade::class);

        try {
            $rede = (int) $request->user()->rede_id;
            $dia = $request->periodo()->de;
            $hoje = $request->hoje();
            $filtros = $request->filtros();

            $atividades = $this->service->paginaDoPeriodo($rede, $dia, $dia, $filtros, $request->cursor())->withQueryString();
            $linhas = $this->narrador->narrar($atividades->items(), $rede);
            $partidas = $this->service->operacoesPartidas($rede, $dia, $dia, $filtros, $atividades);
            $resumo = $this->service->resumoDoDia($rede, $dia, $filtros);
            $pontos = $this->narrador->narrarPontos($resumo->pontos, $rede);
            ['pessoas' => $pessoas, 'unidades' => $unidades] = $this->service->opcoesDosFiltros($rede);

            // Para onde um recorte invalido volta (RecorteAuditoriaRequest::getRedirectUrl).
            $request->session()->put(RecorteAuditoriaRequest::ULTIMA_TELA, $request->fullUrl());

            return view('auditoria::index', compact(
                'dia', 'hoje', 'filtros', 'atividades', 'linhas', 'partidas', 'resumo', 'pontos', 'pessoas', 'unidades',
            ));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a auditoria');
        }
    }

    /**
     * Planilha (CSV/XLSX) de um periodo, com os filtros da tela, escrita direto na resposta.
     * O registro na trilha vem antes do envio: a exportacao ja foi aceita (autorizada e
     * validada), e o arquivo e gerado enquanto sai.
     */
    public function exportar(ExportarAuditoriaRequest $request): StreamedResponse|RedirectResponse|JsonResponse
    {
        $this->authorize('exportar', Atividade::class);

        try {
            $usuario = $request->user();
            [$de, $ate, $formato, $filtros] = [$request->de(), $request->ate(), $request->formato(), $request->filtros()];

            $this->exportacao->registrarPlanilha($usuario, $de, $ate, $formato, $filtros);

            return response()->streamDownload(
                fn () => $this->exportacao->escreverPlanilha((int) $usuario->rede_id, $de, $ate, $filtros, $formato, 'php://output'),
                $this->exportacao->nomeDoArquivo($usuario->rede, $formato->extensao(), $de, $ate),
                ['Content-Type' => $formato->mime()],
            );
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao exportar a auditoria');
        }
    }

    /** PDF do dia, com os filtros da tela. So fica na trilha depois de gerado. */
    public function pdf(ExportarPdfAuditoriaRequest $request): Response|RedirectResponse|JsonResponse
    {
        $this->authorize('exportar', Atividade::class);

        try {
            $usuario = $request->user();
            $dia = $request->periodo()->de;
            $filtros = $request->filtros();

            $resposta = Pdf::loadView('auditoria::pdf', $this->exportacao->pdfDoDia($usuario, $dia, $filtros))
                ->download($this->exportacao->nomeDoArquivo($usuario->rede, 'pdf', $dia));
            $this->exportacao->registrarPdf($usuario, $dia, $filtros);

            return $resposta;
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao gerar o PDF da auditoria');
        }
    }
}
