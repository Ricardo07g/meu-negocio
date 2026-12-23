<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Configuracoes\{AjusteDoItem, CatalogoDeSeguranca, ItemComAjustes, ItemComAlertaDosModos, ItemComConfirmacaoPropria, ItemComModos, ItemDeSeguranca, ItemOpcional, NivelDeSeguranca};
use App\Modules\Seguranca\Enums\QuandoTrocarSenha;
use App\Modules\Seguranca\Exceptions\{CodigoRecusadoNasConfiguracoes, ContaBloqueadaNasConfiguracoes};
use App\Modules\Seguranca\Requests\{AlterarAjusteRequest, AlterarConfiguracaoRequest, AlterarModoRequest, PedirTrocaDeSenhaRequest};
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade, TrocaDeSenha};
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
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
        private readonly BloqueioDeConta $bloqueio,
        private readonly ConfirmacaoDeIdentidade $confirmacao,
        private readonly TrocaDeSenha $trocaDeSenha,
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
                    // Fora da nota (ADR-0037): "Opcional: nao muda a nota" no lugar de "+N pts".
                    'opcional' => $item instanceof ItemOpcional,
                    'sempreAtivo' => $item->sempreAtivo(),
                    'ativo' => $item->ativo($rede),
                    'oQueMuda' => $item->oQueMuda(),
                    // A janela de ligar: so o gravado, num item com modos ou escolhas; os outros, o (i).
                    'oQueMudaAoLigar' => $item instanceof ItemComModos || $item instanceof ItemComAjustes ? $item->oQueMudaAoLigar($rede) : $item->oQueMuda(),
                    'semIsso' => $item->semIsso(),
                    'comoFunciona' => $item->comoFunciona(),
                    'modos' => $item instanceof ItemComModos ? $this->opcoes($item, $rede) : null,
                    'avisoDosModos' => $item instanceof ItemComAlertaDosModos ? $item->avisoDosModos($rede) : null,
                    'modo' => $item instanceof ItemComModos ? $item->modo($rede) : null,
                    'legendaDosModos' => $item instanceof ItemComModos ? $item->legendaDosModos() : null,
                    'avisoDosModosDesligados' => $item instanceof ItemComModos ? $item->avisoDosModosDesligados() : null,
                    // Varias escolhas (ADR-0038): um grupo por escolha.
                    'ajustes' => $item instanceof ItemComAjustes ? $item->ajustes($rede) : null,
                    'avisoDosAjustesDesligados' => $item instanceof ItemComAjustes ? $item->avisoDosAjustesDesligados() : null,
                ], $this->catalogo->itens()),
                'nota' => $nota,
                'nivel' => NivelDeSeguranca::daNota($nota),
                'faltam' => $this->catalogo->faltam($rede),
                'podeAlterar' => $usuario->temDoisFatoresAtivo(),
                // O contador da conta (o mesmo da confirmacao): a janela abre dizendo quanto resta.
                'restantes' => $this->confirmacao->tentativasRestantes($usuario),
                'limiteDeTentativas' => (int) config('seguranca.confirmacao_identidade.tentativas', 5),
                // "Pedir troca de senha a toda a equipe": o andamento do ultimo pedido e o tamanho da equipe.
                'progressoDaTroca' => $this->trocaDeSenha->progresso($rede),
                'totalDaEquipe' => $this->trocaDeSenha->totalDaEquipe($rede),
                'fuso' => (string) config('auditoria.fuso'),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar as configurações de segurança');
        }
    }

    /**
     * JSON para o JS da tela. Recusas sobem como estao — 403 (Request), 404 (chave fora do
     * catalogo) e 422 (`configuracao`/`codigo`, esta com `restantes`) — para a janela mostrar a
     * mensagem; o 5o erro de codigo bloqueia a conta e vira 401 `encerrada` (sessao encerrada); so o
     * inesperado vira o 500 generico do `tratarErro`. O sucesso tambem vai para a sessao: a tela
     * recarrega e o layout mostra o aviso.
     */
    public function alterar(AlterarConfiguracaoRequest $request, string $chave): JsonResponse|RedirectResponse
    {
        return $this->responder($request, 'Erro ao alterar a configuração de segurança', function (Usuario $usuario) use ($request, $chave): JsonResponse {
            $ativa = $request->boolean('ativa');

            ['item' => $item, 'mudou' => $mudou] = $this->configuracoes->alterar($usuario, $chave, $ativa, $request->string('codigo')->toString());

            $estado = $ativa ? 'ativada' : 'desativada';
            if ($item instanceof ItemComConfirmacaoPropria) {
                $mensagem = $item->confirmacaoAoDefinir($ativa, $mudou).($mudou ? ' Registrado na auditoria.' : '');
            } else {
                $mensagem = $mudou
                    ? sprintf('%s %s. Registrado na auditoria.', $item->nome(), $estado)
                    : sprintf('%s já estava %s.', $item->nome(), $estado);
            }
            session()->flash('sucesso', $mensagem);

            return response()->json(['mensagem' => $mensagem]);
        });
    }

    /** Mudar o "como" de um item ligado: mesmo codigo, mesmo contador e mesmos contratos 422/401. */
    public function alterarModo(AlterarModoRequest $request, string $chave): JsonResponse|RedirectResponse
    {
        return $this->responder($request, 'Erro ao alterar o modo da configuração de segurança', function (Usuario $usuario) use ($request, $chave): JsonResponse {
            ['item' => $item, 'mudou' => $mudou] = $this->configuracoes->alterarModo(
                $usuario,
                $chave,
                $request->string('modo')->toString(),
                $request->string('codigo')->toString(),
            );

            $modo = $item->modo($usuario->rede);
            $rotulo = $item->modos()[$modo] ?? '';
            $mensagem = $mudou
                ? $item->confirmacaoDoModo($modo).' Registrado na auditoria.'
                : sprintf('%s já estava assim: %s.', $item->nome(), mb_strtolower($rotulo));
            session()->flash('sucesso', $mensagem);

            return response()->json(['mensagem' => $mensagem]);
        });
    }

    /** Mudar uma escolha de um item ligado (ADR-0038): mesmo codigo, mesmo contador e mesmos contratos 422/401. */
    public function alterarAjuste(AlterarAjusteRequest $request, string $chave, string $ajuste): JsonResponse|RedirectResponse
    {
        return $this->responder($request, 'Erro ao alterar a configuração de segurança', function (Usuario $usuario) use ($request, $chave, $ajuste): JsonResponse {
            ['item' => $item, 'mudou' => $mudou] = $this->configuracoes->alterarAjuste(
                $usuario,
                $chave,
                $ajuste,
                $request->valor(),
                $request->string('codigo')->toString(),
            );

            $mensagem = $mudou
                ? $item->confirmacaoDoAjuste($ajuste).' Registrado na auditoria.'
                : sprintf('%s já estava assim.', $item->nome());
            session()->flash('sucesso', $mensagem);

            return response()->json(['mensagem' => $mensagem]);
        });
    }

    /** O Admin pede a troca de senha a toda a equipe: mesmo codigo, mesmo contador e mesmos contratos 422/401. */
    public function pedirTrocaDeSenha(PedirTrocaDeSenhaRequest $request): JsonResponse|RedirectResponse
    {
        return $this->responder($request, 'Erro ao pedir a troca de senha da equipe', function (Usuario $usuario) use ($request): JsonResponse {
            $quando = $request->quando();
            $vale = $this->configuracoes->pedirTrocaDeSenha($usuario, $quando, $request->string('codigo')->toString());

            if ($quando === QuandoTrocarSenha::Agora) {
                $total = $this->trocaDeSenha->totalDaEquipe($usuario->rede);
                $mensagem = sprintf('Troca de senha pedida para %d %s. Registrado na auditoria.', $total, $total === 1 ? 'pessoa' : 'pessoas');
            } else {
                $mensagem = sprintf(
                    'Troca de senha agendada para %s, a partir da meia-noite. Registrado na auditoria.',
                    $vale->setTimezone((string) config('auditoria.fuso'))->format('d/m'),
                );
            }
            session()->flash('sucesso', $mensagem);

            return response()->json(['mensagem' => $mensagem]);
        });
    }

    /**
     * As opcoes de um item com modos, com os textos que a tela e a janela mostram.
     *
     * `alerta` (vermelho, antes do efeito) e `botao` so num item com alerta dos modos.
     *
     * @return array<string, array{rotulo: string, explicacao: string, efeito: string, pergunta: string, alerta: ?string, botao: ?string}>
     */
    private function opcoes(ItemComModos $item, Rede $rede): array
    {
        $comAlerta = $item instanceof ItemComAlertaDosModos ? $item : null;
        $opcoes = [];
        foreach ($item->modos() as $valor => $rotulo) {
            $opcoes[(string) $valor] = [
                'rotulo' => $rotulo,
                'explicacao' => $item->explicacaoDoModo((string) $valor),
                'efeito' => $item->efeitoDoModo((string) $valor),
                'pergunta' => $item->perguntaDoModo((string) $valor),
                'alerta' => $comAlerta?->alertaDoModo($rede, (string) $valor),
                'botao' => $comAlerta?->botaoDoModo((string) $valor),
            ];
        }

        return $opcoes;
    }

    /** @param \Closure(Usuario): JsonResponse $acao */
    private function responder(Request $request, string $erroGenerico, \Closure $acao): JsonResponse|RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            return $acao($usuario);
        } catch (CodigoRecusadoNasConfiguracoes $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
                'restantes' => $e->restantes,
            ], 422);
        } catch (ContaBloqueadaNasConfiguracoes) {
            /** @var Usuario $usuario */
            $usuario = $request->user();
            $mensagem = $this->bloqueio->mensagem($usuario->refresh());

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            // A janela leva ao login: la a mensagem tambem fica (sessao nova).
            $request->session()->flash('erro', $mensagem);

            return response()->json(['message' => $mensagem, 'encerrada' => true], 401);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->tratarErro($e, $erroGenerico);
        }
    }
}
