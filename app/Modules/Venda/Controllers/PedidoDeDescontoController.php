<?php

declare(strict_types=1);

namespace App\Modules\Venda\Controllers;

use App\Exceptions\NegocioException;
use App\Http\Controllers\Controller;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Requests\PedirAprovacaoRequest;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Modules\Venda\Support\LeitorDaVenda;
use App\Traits\{DefineEmpresaDeCriacao, TratamentoErros};
use Illuminate\Http\{JsonResponse, Request};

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

            $pedido = $this->comEmpresaDeCriacao($empresaId, fn (): AprovacaoDeDesconto => $this->aprovacoes->pedir(
                $this->pessoa($request),
                $this->leitor->ler($request, $empresaId),
                (string) $request->validated('motivo'),
                $request->formularioDaVenda(),
            ));

            return response()->json($this->resumo($pedido), 201);
        } catch (NegocioException $e) {
            // Recusa de regra e 422 com a mensagem na tela (o tratarErro responderia 500).
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return $this->tratarErroJson($e, 'Erro ao pedir aprovação de desconto');
        }
    }

    public function situacao(Request $request, int $aprovacao): JsonResponse
    {
        return response()->json($this->resumo($this->aprovacoes->doSolicitante($this->pessoa($request), $aprovacao)));
    }

    public function cancelar(Request $request, int $aprovacao): JsonResponse
    {
        $pessoa = $this->pessoa($request);
        $pedido = $this->aprovacoes->doSolicitante($pessoa, $aprovacao);
        $this->aprovacoes->cancelar($pedido, $pessoa);

        return response()->json($this->resumo($pedido));
    }

    /** @return array{id: int, situacao: string, aprovador: string|null, motivo_recusa: string|null, segundos_restantes: int} */
    private function resumo(AprovacaoDeDesconto $pedido): array
    {
        return [
            'id' => $pedido->id,
            'situacao' => $pedido->situacao->value,
            'aprovador' => $pedido->aprovador?->nome,
            'motivo_recusa' => $pedido->motivo_recusa,
            'segundos_restantes' => $pedido->segundosRestantes(),
        ];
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
