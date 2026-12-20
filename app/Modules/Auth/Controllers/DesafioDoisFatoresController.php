<?php

declare(strict_types=1);

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Auth\Requests\DesafioDoisFatoresRequest;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Auth\Support\PendenciaDoisFatores;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Segunda etapa do login (ADR-0022). O usuario chega aqui com a senha ja
 * conferida, mas DESLOGADO: so existe uma pendencia na sessao.
 */
class DesafioDoisFatoresController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private DoisFatoresService $service,
    ) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            $pendencia = $this->pendencia($request);
            $usuario = $pendencia->usuario();

            if ($usuario === null) {
                return $this->voltarAoLogin($request, 'Sua verificação expirou. Entre com email e senha novamente.');
            }

            $restantes = $pendencia->errosRestantes();
            $erros = PendenciaDoisFatores::MAXIMO_DE_ERROS - $restantes;

            return view('auth::dois-fatores', [
                // So aparece depois do primeiro erro.
                'restantes' => $erros > 0 ? $restantes : null,
                'admin' => $usuario->ehAdminDoSistema(),
                'chamando' => $erros >= 2,
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a verificação em duas etapas');
        }
    }

    public function verificar(DesafioDoisFatoresRequest $request): RedirectResponse
    {
        try {
            $pendencia = $this->pendencia($request);
            $usuario = $pendencia->usuario();

            if ($usuario === null) {
                return $this->voltarAoLogin($request, 'Sua verificação expirou. Entre com email e senha novamente.');
            }

            $recuperacao = $request->filled('codigo_recuperacao');

            $valido = $recuperacao
                ? $this->service->usarCodigoRecuperacao($usuario, (string) $request->input('codigo_recuperacao'))
                : $this->service->verificarCodigo($usuario, (string) $request->input('codigo'));

            if (! $valido) {
                RegistroDeAcessos::tentativa($usuario, DescricaoAtividade::CodigoIncorreto);

                if (! $pendencia->registrarErro()) {
                    return $this->voltarAoLogin($request, 'Muitas tentativas inválidas. Entre com email e senha novamente.');
                }

                return back()->withErrors([$recuperacao ? 'codigo_recuperacao' : 'codigo' => 'Código inválido.']);
            }

            $pendencia->descartar();
            // O FormRequest e uma copia: o listener do Login le a requisicao global.
            request()->attributes->set(RegistroDeAcessos::VIA_DA_ENTRADA, 'senha+2fa');
            Auth::login($usuario);
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao validar a verificação em duas etapas');
        }
    }

    private function pendencia(Request $request): PendenciaDoisFatores
    {
        return new PendenciaDoisFatores($request->session());
    }

    private function voltarAoLogin(Request $request, string $mensagem): RedirectResponse
    {
        $this->pendencia($request)->descartar();

        return redirect()->route('login')->with('erro', $mensagem);
    }
}
