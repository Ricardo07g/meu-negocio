<?php

declare(strict_types=1);

namespace App\Modules\Venda\Controllers;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Exceptions\{DescontoDentroDoLimiteException, NegocioException};
use App\Http\Controllers\Controller;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Requests\PedirAprovacaoRequest;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Modules\Venda\Support\LeitorDaVenda;
use App\Traits\{DefineEmpresaDeCriacao, TratamentoErros};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;

/** O lado de quem vende: pedir, acompanhar e desistir. So enxerga os proprios pedidos (404 no resto). */
class PedidoDeDescontoController extends Controller
{
    use DefineEmpresaDeCriacao;
    use TratamentoErros;

    public function __construct(
        private AprovacoesDeDesconto $aprovacoes,
        private LeitorDaVenda $leitor,
    ) {}

    public function pedir(PedirAprovacaoRequest $request): JsonResponse
    {
        try {
            $empresaId = $request->empresaDaVenda();

            $pedido = $this->naUnidade($empresaId, fn (): AprovacaoDeDesconto => $this->aprovacoes->pedir(
                $this->pessoa($request),
                $this->leitor->ler($request, $empresaId),
                (string) $request->validated('motivo'),
                $request->formularioDaVenda(),
            ));

            return response()->json($pedido->resumoParaQuemPediu(), 201);
        } catch (DescontoDentroDoLimiteException $e) {
            return response()->json(['message' => $e->getMessage(), 'codigo' => $e::CODIGO, 'limite' => $e->limite], 422);
        } catch (NegocioException $e) {
            // Recusa de regra e 422 com a mensagem na tela (o tratarErro responderia 500).
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return $this->tratarErroJson($e, 'Erro ao pedir aprovação de desconto');
        }
    }

    public function situacao(Request $request, int $aprovacao): JsonResponse
    {
        return response()->json($this->aprovacoes->doSolicitante($this->pessoa($request), $aprovacao)->resumoParaQuemPediu());
    }

    /**
     * `situacao` e o que a tela mostrava ao clicar (sem ela, cancela o que estiver vivo). Se o pedido foi
     * decidido nesse meio tempo, nada e cancelado: a resposta leva a decisao, e a tela a mostra.
     */
    public function cancelar(Request $request, int $aprovacao): JsonResponse
    {
        $vista = $request->validate(['situacao' => ['nullable', Rule::enum(Situacao::class)->only(Situacao::vivas())]])['situacao'] ?? null;
        $pessoa = $this->pessoa($request);
        $pedido = $this->aprovacoes->doSolicitante($pessoa, $aprovacao);
        $this->aprovacoes->cancelar($pedido, $pessoa, seAinda: $vista === null ? null : Situacao::from($vista));

        return response()->json($pedido->resumoParaQuemPediu());
    }

    private function pessoa(Request $request): Usuario
    {
        /** @var Usuario $pessoa */
        $pessoa = $request->user();

        return $pessoa;
    }

    private function tratarErroJson(\Throwable $e, string $contexto): JsonResponse
    {
        $resposta = $this->tratarErro($e, $contexto);

        return $resposta instanceof JsonResponse
            ? $resposta
            : response()->json(['message' => 'Ocorreu um erro inesperado. Tente novamente.'], 500);
    }
}
