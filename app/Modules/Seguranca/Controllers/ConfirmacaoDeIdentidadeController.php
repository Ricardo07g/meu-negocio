<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\ResultadoConfirmacao;
use App\Modules\Seguranca\Requests\ConfirmarIdentidadeRequest;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Tela "confirme que e voce" (GuardaBot parte 2, fase B). Fica fora de toda exigencia de confirmacao. */
class ConfirmacaoDeIdentidadeController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private ConfirmacaoDeIdentidade $service,
    ) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            $usuario = $request->user();

            return view('seguranca::confirmar-identidade', [
                'metodo' => $this->service->metodo($usuario),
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
            $resultado = $this->service->tentar($request, $request->user(), (string) $request->input('valor'));

            if ($resultado === ResultadoConfirmacao::Estourada) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')
                    ->with('erro', 'Não foi possível confirmar sua identidade. Entre novamente.');
            }

            if ($resultado === ResultadoConfirmacao::Aguardar) {
                $minutos = $this->service->minutosParaTentarDeNovo($request->user());

                return back()->withErrors(['valor' => "Muitas tentativas. Tente novamente em {$minutos} minutos."]);
            }

            if ($resultado === ResultadoConfirmacao::Recusada) {
                return back()->withErrors(['valor' => 'Código ou senha inválidos.']);
            }

            $destino = $this->service->destino($request);
            $eraAcao = $this->service->destinoEraAcao($request);
            $request->session()->forget([ConfirmacaoDeIdentidade::CHAVE_DESTINO, ConfirmacaoDeIdentidade::CHAVE_DESTINO_REPETIR]);

            $resposta = $destino !== null ? redirect()->to($destino) : redirect()->route('dashboard');

            return $destino !== null && $eraAcao
                ? $resposta->with('sucesso', 'Identidade confirmada. Repita a ação.')
                : $resposta;
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao confirmar a identidade');
        }
    }
}
