<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Configuracoes\{CatalogoDeSeguranca, ItemDeSeguranca, NivelDeSeguranca};
use App\Modules\Seguranca\Requests\AlterarConfiguracaoRequest;
use App\Modules\Seguranca\Services\ConfiguracoesDeSeguranca;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Seguranca > Configuracoes (spec 8.1 e 8.3): a nota da rede e os itens do catalogo, so para o
 * Admin da rede. Mudar um item e um PATCH por AJAX que exige o codigo do app autenticador.
 */
class ConfiguracoesDeSegurancaController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private readonly CatalogoDeSeguranca $catalogo,
        private readonly ConfiguracoesDeSeguranca $configuracoes,
    ) {}

    public function index(Request $request): View|RedirectResponse|JsonResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();
            $rede = $usuario->rede;
            $this->authorize('configurarSeguranca', $rede);

            $nota = $this->catalogo->nota($rede);

            return view('seguranca::configuracoes', [
                'itens' => array_map(fn (ItemDeSeguranca $item): array => [
                    'chave' => $item->chave(),
                    'nome' => $item->nome(),
                    'descricao' => $item->descricao(),
                    'icone' => $item->icone(),
                    'peso' => $item->peso(),
                    'sempreAtivo' => $item->sempreAtivo(),
                    'ativo' => $item->ativo($rede),
                    'oQueMuda' => $item->oQueMuda(),
                    'semIsso' => $item->semIsso(),
                    'comoFunciona' => $item->comoFunciona(),
                ], $this->catalogo->itens()),
                'nota' => $nota,
                'nivel' => NivelDeSeguranca::daNota($nota),
                'faltam' => $this->catalogo->faltam($rede),
                'podeAlterar' => $usuario->temDoisFatoresAtivo(),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar as configurações de segurança');
        }
    }

    /**
     * JSON para o JS da tela. Recusas sobem como estao — 403 (Request), 404 (chave fora do
     * catalogo) e 422 (`configuracao`/`codigo`) — para a janela mostrar a mensagem; so o
     * inesperado vira o 500 generico do `tratarErro`. O sucesso tambem vai para a sessao: a tela
     * recarrega e o layout mostra o aviso.
     */
    public function alterar(AlterarConfiguracaoRequest $request, string $chave): JsonResponse|RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();
            $ativa = $request->boolean('ativa');

            ['item' => $item, 'mudou' => $mudou] = $this->configuracoes->alterar($usuario, $chave, $ativa, $request->string('codigo')->toString());

            $estado = $ativa ? 'ativada' : 'desativada';
            $mensagem = $mudou
                ? sprintf('%s %s. Registrado na auditoria.', $item->nome(), $estado)
                : sprintf('%s já estava %s.', $item->nome(), $estado);
            session()->flash('sucesso', $mensagem);

            return response()->json(['mensagem' => $mensagem]);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao alterar a configuração de segurança');
        }
    }
}
