<?php

declare(strict_types=1);

namespace App\Modules\Venda\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Requests\RecusarDescontoRequest;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Traits\TratamentoErros;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\View\View;

/**
 * O lado de quem aprova: a lista (o que espera, em cima; o historico, embaixo), o detalhe e as duas
 * decisoes. Pedido de outra rede ou unidade e 404; dentro do alcance mas acima do teto, ou o proprio, 403.
 */
class AprovacoesDeDescontoController extends Controller
{
    use TratamentoErros;

    public function __construct(private AprovacoesDeDesconto $aprovacoes) {}

    public function index(Request $request): View|RedirectResponse|JsonResponse
    {
        try {
            $this->authorize('viewAny', AprovacaoDeDesconto::class);
            $pessoa = $this->pessoa($request);

            return view('venda::aprovacoes.index', [
                'pendentes' => $this->aprovacoes->pendentesPara($pessoa)->with(['solicitante', 'empresa'])->oldest('expira_em')->oldest('id')->get(),
                'historico' => $this->aprovacoes->historicoPara($pessoa)->with(['solicitante', 'aprovador', 'empresa'])->latest('id')->paginate(20),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar aprovações de desconto');
        }
    }

    public function show(Request $request, int $aprovacao): View|RedirectResponse|JsonResponse
    {
        try {
            $pedido = $this->pedido($request, $aprovacao);
            $this->authorize('view', $pedido);

            return view('venda::aprovacoes.show', ['pedido' => $pedido->load(['solicitante', 'aprovador', 'empresa'])]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao abrir pedido de desconto');
        }
    }

    public function aprovar(Request $request, int $aprovacao): RedirectResponse|JsonResponse
    {
        $pessoa = $this->pessoa($request);
        $pedido = $this->pedido($request, $aprovacao);
        $this->authorize('aprovar', $pedido);

        try {
            $this->aprovacoes->aprovar($pedido, $pessoa);

            return redirect()->route('aprovacoes-desconto.index')->with('sucesso', sprintf(
                'Desconto de %s aprovado. %s tem %d minutos para salvar a venda.',
                $pedido->percentualTexto(), $this->quemPediu($pedido), AprovacoesDeDesconto::MINUTOS,
            ));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao aprovar desconto');
        }
    }

    public function recusar(RecusarDescontoRequest $request, int $aprovacao): RedirectResponse|JsonResponse
    {
        $pessoa = $this->pessoa($request);
        $pedido = $this->pedido($request, $aprovacao);
        $this->authorize('recusar', $pedido);

        try {
            $this->aprovacoes->recusar($pedido, $pessoa, (string) $request->validated('motivo'));

            return redirect()->route('aprovacoes-desconto.index')->with('sucesso', "Pedido de {$this->quemPediu($pedido)} recusado.");
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao recusar desconto');
        }
    }

    private function quemPediu(AprovacaoDeDesconto $pedido): string
    {
        return (string) ($pedido->solicitante->nome ?? 'Quem pediu');
    }

    /** O pedido alcancado vai para a rota: se a Policy negar, a trilha cita o pedido (RegistroDeNegacoes). */
    private function pedido(Request $request, int $id): AprovacaoDeDesconto
    {
        $pedido = $this->aprovacoes->encontrarPara($this->pessoa($request), $id);
        $request->route()?->setParameter('aprovacao', $pedido);

        return $pedido;
    }

    private function pessoa(Request $request): Usuario
    {
        /** @var Usuario $pessoa */
        $pessoa = $request->user();

        return $pessoa;
    }
}
