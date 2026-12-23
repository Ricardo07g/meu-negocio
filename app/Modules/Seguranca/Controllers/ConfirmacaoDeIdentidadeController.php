<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao, ResultadoConfirmacao};
use App\Modules\Seguranca\Requests\ConfirmarIdentidadeRequest;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade, PoliticaDeConfirmacao, SuspensaoDeConta};
use App\Modules\Seguranca\Support\PasseDeDownload;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Tela "confirme que e voce" (GuardaBot parte 2, fase B). Fica fora de toda exigencia de confirmacao. */
class ConfirmacaoDeIdentidadeController extends Controller
{
    use TratamentoErros;

    /** Flash da recusa por codigo ja usado (nao contou): a tela seguinte nao mostra "Restam N". */
    private const CODIGO_JA_USADO = 'seguranca.codigo_ja_usado';

    public function __construct(
        private ConfirmacaoDeIdentidade $service,
        private BloqueioDeConta $bloqueio,
        private PasseDeDownload $passe,
        private PoliticaDeConfirmacao $politica,
    ) {}

    /**
     * A pagina pergunta antes de enviar o formulario (ADR-0038): a acao destas partes precisa de
     * confirmacao agora? Se precisa, de que forma — o codigo, a senha ou, com "so o codigo" e sem
     * 2FA, configurar no Meu Perfil. So orienta a pagina: quem barra e o `confirmar.identidade`.
     */
    public function situacao(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();
        $rede = $usuario->rede;
        $partes = array_values(array_filter(array_map(
            fn (string $parte): ?ParteDaConfirmacao => ParteDaConfirmacao::tryFrom(trim($parte)),
            explode(',', (string) $request->query('partes', '')),
        )));
        $pelaParte = $partes !== [] && $this->politica->exige($rede, ...$partes);
        $metodo = $pelaParte ? $this->politica->metodo($rede) : MetodoDeConfirmacao::SenhaOuCodigo;
        $temCodigo = $usuario->temDoisFatoresAtivo();

        if (! $pelaParte && ! $this->service->exigida($request)) {
            $precisa = false;
        } elseif ($metodo === MetodoDeConfirmacao::SoCodigo) {
            $precisa = ! $temCodigo || ! $this->service->validaPorSegundoFator($request);
        } else {
            $precisa = ! $this->service->valida($request);
        }

        return response()->json([
            'precisa' => $precisa,
            'forma' => $metodo === MetodoDeConfirmacao::SoCodigo && ! $temCodigo ? 'configurar_2fa' : ($temCodigo ? 'codigo' : 'senha'),
            'minutos' => $temCodigo ? $this->politica->minutosDoCodigo($rede) : PoliticaDeConfirmacao::MINUTOS_DA_SENHA,
            'minutos_do_codigo' => PoliticaDeConfirmacao::rotuloDosMinutos($this->politica->minutosDoCodigo($rede)),
            'restantes' => $this->service->tentativasRestantes($usuario),
            'perfil_url' => route('perfil.index', ['aba' => 'seguranca']),
            'login_url' => route('login'),
        ]);
    }

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            $usuario = $request->user();

            $limite = (int) config('seguranca.confirmacao_identidade.tentativas', 5);
            $restantes = $this->service->tentativasRestantes($usuario);
            $erros = $limite - $restantes;

            return view('seguranca::confirmar-identidade', [
                // So a pagina onde a acao/download comecou: o destino de uma leitura e a propria tela
                // protegida, e voltar para ela reabriria esta. Sem isso, o painel.
                'voltar' => ($this->service->destinoEraAcao($request) ? $this->service->destino($request) : null)
                    ?? route('dashboard'),
                'metodo' => $this->service->metodo($usuario),
                // So aparece depois do primeiro erro (e nao depois de um codigo ja usado, que nao
                // conta); a ajuda chama a atencao a partir do 2o.
                'restantes' => $erros > 0 && ! $request->session()->get(self::CODIGO_JA_USADO) ? $restantes : null,
                'chamando' => $erros >= 2,
                'admin' => $usuario->ehAdminDoSistema(),
                // Qual formulario errou (o da ajuda manda `origem`): o erro vai para ele. Nunca o valor.
                'erroNaRecuperacao' => $request->old('origem') === 'recuperacao',
                // Quem confirma com a senha (vale 5 min) ve quanto o codigo do celular rende (ADR-0038).
                'incentivoAoCodigo' => $usuario->temDoisFatoresAtivo()
                    ? null
                    : PoliticaDeConfirmacao::rotuloDosMinutos($this->politica->minutosDoCodigo($usuario->rede)),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a confirmação de identidade');
        }
    }

    public function confirmar(ConfirmarIdentidadeRequest $request): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return $this->confirmarNaPagina($request);
        }

        try {
            // Sem trim: a senha vale como foi digitada (o codigo do 2FA e normalizado no service).
            $usuario = $request->user();
            $resultado = $this->service->tentar($request, $usuario, (string) $request->input('valor'));

            if ($resultado === ResultadoConfirmacao::Estourada) {
                // O ouvinte do estouro pode ter suspendido a conta (usuario comum, area logada
                // ativa) numa outra instancia: a mensagem le o banco. Suspensa, vale a suspensao —
                // que so o Admin desfaz —, nao o horario do bloqueio.
                $usuario->refresh();
                $mensagem = $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : $this->bloqueio->mensagem($usuario);

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with('erro', $mensagem);
            }

            if ($resultado === ResultadoConfirmacao::Aguardar) {
                $minutos = $this->service->minutosParaTentarDeNovo($request->user());

                return back()->withErrors(['valor' => "Muitas tentativas. Tente novamente em {$minutos} minutos."]);
            }

            if ($resultado === ResultadoConfirmacao::JaUsado) {
                // Nao contou como erro: a tela nao fala em tentativas restantes desta vez.
                return back()
                    ->withErrors(['valor' => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO])
                    ->withInput(['origem' => ''])
                    ->with(self::CODIGO_JA_USADO, true);
            }

            if ($resultado === ResultadoConfirmacao::Recusada) {
                // Com 2FA a senha nao vale aqui: o erro fala so do codigo (do app ou de recuperacao).
                return back()
                    ->withErrors(['valor' => $this->service->metodo($usuario) === 'codigo' ? 'Código inválido.' : 'Senha incorreta.'])
                    ->withInput(['origem' => $request->input('origem') === 'recuperacao' ? 'recuperacao' : '']);
            }

            $destino = $this->service->destino($request);
            $eraAcao = $this->service->destinoEraAcao($request);
            $request->session()->forget([ConfirmacaoDeIdentidade::CHAVE_DESTINO, ConfirmacaoDeIdentidade::CHAVE_DESTINO_REPETIR]);

            $resposta = $destino !== null ? redirect()->to($destino) : redirect()->route('dashboard');

            // Modo "a cada download": a pessoa volta para a tela de onde pediu e o arquivo baixa
            // sozinho (meta no layout + mn-admin.js), com o botao para quando nao comecar.
            $download = $this->service->doProprioSite($request, $this->passe->emitidoAgora($request));

            if ($download !== null) {
                return $resposta
                    ->with('sucesso', 'Identidade confirmada. O download vai começar.')
                    ->with('download_automatico', $download);
            }

            return $destino !== null && $eraAcao
                ? $resposta->with('sucesso', 'Identidade confirmada. Repita a ação.')
                : $resposta;
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao confirmar a identidade');
        }
    }

    /**
     * A janela sobre o formulario (ADR-0038): o mesmo `tentar` da tela, com resposta em JSON. A
     * pagina reenvia o formulario sozinha no 200; o 5o erro encerra a sessao (401 `encerrada`).
     */
    private function confirmarNaPagina(ConfirmarIdentidadeRequest $request): JsonResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            // O codigo da janela e da acao do formulario: um download pedido antes e abandonado
            // (modo "a cada download") nao vira passagem com ele — como o `pedir()` da tela inteira.
            $this->passe->descartarPedido($request);
            $resultado = $this->service->tentar($request, $usuario, (string) $request->input('valor'));

            return match ($resultado) {
                ResultadoConfirmacao::Confirmada => $this->confirmadaNaPagina($request),
                ResultadoConfirmacao::Estourada => $this->encerradaNaPagina($request, $usuario),
                ResultadoConfirmacao::Aguardar => response()->json([
                    'message' => "Muitas tentativas. Tente novamente em {$this->service->minutosParaTentarDeNovo($usuario)} minutos.",
                    'errors' => ['valor' => ["Muitas tentativas. Tente novamente em {$this->service->minutosParaTentarDeNovo($usuario)} minutos."]],
                    'restantes' => null,
                ], 422),
                ResultadoConfirmacao::JaUsado => response()->json([
                    'message' => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO,
                    'errors' => ['valor' => [ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO]],
                    'restantes' => null,
                ], 422),
                ResultadoConfirmacao::Recusada => $this->recusadaNaPagina($usuario),
            };
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Não foi possível confirmar agora. Tente de novo.'], 500);
        }
    }

    private function confirmadaNaPagina(Request $request): JsonResponse
    {
        // A janela nao sai da pagina: nenhum destino guardado por um pedido anterior vale mais.
        $request->session()->forget([ConfirmacaoDeIdentidade::CHAVE_DESTINO, ConfirmacaoDeIdentidade::CHAVE_DESTINO_REPETIR]);

        return response()->json(['confirmada' => true]);
    }

    private function recusadaNaPagina(Usuario $usuario): JsonResponse
    {
        $mensagem = $this->service->metodo($usuario) === 'codigo' ? 'Código inválido.' : 'Senha incorreta.';

        return response()->json([
            'message' => $mensagem,
            'errors' => ['valor' => [$mensagem]],
            'restantes' => $this->service->tentativasRestantes($usuario),
        ], 422);
    }

    private function encerradaNaPagina(Request $request, Usuario $usuario): JsonResponse
    {
        $usuario->refresh();
        $mensagem = $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : $this->bloqueio->mensagem($usuario);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // A pagina leva ao login: la a mensagem tambem fica (sessao nova).
        $request->session()->flash('erro', $mensagem);

        return response()->json(['message' => $mensagem, 'encerrada' => true], 401);
    }
}
