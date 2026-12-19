<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Auditoria\Requests\{ExportarAuditoriaRequest, ExportarPdfAuditoriaRequest, FiltrarAuditoriaRequest, RecorteAuditoriaRequest};
use App\Modules\Auditoria\Services\{AuditoriaService, ExportacaoAuditoriaService};
use App\Modules\Auditoria\Support\PeriodoAuditoria;
use App\Traits\TratamentoErros;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\{JsonResponse, RedirectResponse, Response};
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Relatorio da auditoria: o que o dono da rede e a equipe fizeram num periodo (de 1 a 31 dias)
 * — na tela, numa planilha de um periodo ou no PDF do dia. So o Admin (AtividadePolicy); a rede
 * e sempre a de quem consulta.
 */
class AuditoriaController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private readonly AuditoriaService $service,
        private readonly Narrador $narrador,
        private readonly ExportacaoAuditoriaService $exportacao,
    ) {}

    /**
     * A tela de um periodo (1 a 31 dias) com os filtros — ou, num pedido JSON (o "Carregar
     * mais" do JS), so o proximo bloco da linha do tempo: `html` com os itens e `proxima` com o
     * endereco do bloco seguinte (null no fim). O bloco nao traz a coluna Resumo nem vira a
     * "ultima tela" para onde um recorte invalido volta.
     *
     * A tela e o bloco saem no MESMO endereco: as duas respostas levam `Vary: Accept`, senao o
     * cache do navegador (voltar/avancar) poderia devolver o JSON no lugar da pagina.
     *
     * JsonResponse: falha num pedido JSON/AJAX sai do `tratarErro` como JSON.
     */
    public function index(FiltrarAuditoriaRequest $request): Response|RedirectResponse|JsonResponse
    {
        $this->authorize('viewAny', Atividade::class);

        try {
            $rede = (int) $request->user()->rede_id;
            $periodo = $request->periodo();
            $filtros = $request->filtros();
            [$de, $ate] = [$periodo->de, $periodo->ate];

            $atividades = $this->service->paginaDoPeriodo($rede, $de, $ate, $filtros, $request->cursor())->withQueryString();
            $linhas = $this->narrador->narrar($atividades->items(), $rede);
            $partidas = $this->service->operacoesPartidas($rede, $de, $ate, $filtros, $atividades);
            ['pessoas' => $pessoas, 'unidades' => $unidades] = $this->service->opcoesDosFiltros($rede);
            $variasUnidades = $unidades->count() > 1;

            if ($request->expectsJson()) {
                return response()->json([
                    'html' => view('auditoria::_itens', compact('periodo', 'linhas', 'partidas', 'variasUnidades'))->render(),
                    'proxima' => $atividades->nextPageUrl(),
                ])->setVary('Accept', false);
            }

            // O cabecalho da linha do tempo conta com todos os filtros; a coluna Resumo (e o
            // "Todas as pessoas" dela) so com o escopo — periodo e unidade.
            $totais = $this->service->totais($rede, $de, $ate, $filtros);
            $totaisDoEscopo = $filtros->escopo()->parametros() === $filtros->parametros()
                ? $totais
                : $this->service->totais($rede, $de, $ate, $filtros->escopo());
            $resumo = $this->service->resumoDoPeriodo($rede, $de, $ate, $filtros);
            $atalhos = PeriodoAuditoria::atalhos($periodo->hoje);

            // Para onde um recorte invalido volta (RecorteAuditoriaRequest::getRedirectUrl).
            $request->session()->put(RecorteAuditoriaRequest::ULTIMA_TELA, $request->fullUrl());

            return response()->view('auditoria::index', compact(
                'periodo', 'atalhos', 'filtros', 'atividades', 'linhas', 'partidas', 'totais', 'totaisDoEscopo',
                'resumo', 'pessoas', 'unidades', 'variasUnidades',
            ))->setVary('Accept', false);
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
