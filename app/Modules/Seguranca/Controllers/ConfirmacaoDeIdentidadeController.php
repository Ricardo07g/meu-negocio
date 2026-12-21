<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\ResultadoConfirmacao;
use App\Modules\Seguranca\Requests\ConfirmarIdentidadeRequest;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade, SuspensaoDeConta};
use App\Modules\Seguranca\Support\PasseDeDownload;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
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
    ) {}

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
                'convidarParaDoisFatores' => $usuario->ehAdminDoSistema() && ! $usuario->temDoisFatoresAtivo(),
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a confirmação de identidade');
        }
    }

    public function confirmar(ConfirmarIdentidadeRequest $request): RedirectResponse
    {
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
}
