<?php

declare(strict_types=1);

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Auth\Requests\DesafioDoisFatoresRequest;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Auth\Support\PendenciaDoisFatores;
use App\Modules\Seguranca\Enums\OrigemDoBloqueio;
use App\Modules\Seguranca\Services\BloqueioDeConta;
use App\Modules\Usuario\Models\Usuario;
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
        private BloqueioDeConta $bloqueio,
    ) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            $pendencia = $this->pendencia($request);
            $usuario = $pendencia->usuario();

            if ($usuario === null) {
                return $this->voltarAoLogin($request, $this->motivoDaPendenciaInvalida($pendencia));
            }

            $restantes = $pendencia->errosRestantes($usuario);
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
                return $this->voltarAoLogin($request, $this->motivoDaPendenciaInvalida($pendencia));
            }

            $recuperacao = $request->filled('codigo_recuperacao');

            $valido = $recuperacao
                ? $this->service->usarCodigoRecuperacao($usuario, (string) $request->input('codigo_recuperacao'))
                : $this->service->verificarCodigo($usuario, (string) $request->input('codigo'));

            if (! $valido) {
                RegistroDeAcessos::tentativa($usuario, DescricaoAtividade::CodigoIncorreto);

                // Conta na pendencia e na conta: o 5o erro de qualquer um dos dois bloqueia.
                if (! $pendencia->registrarErro($usuario)) {
                    $this->bloqueio->bloquear($usuario, OrigemDoBloqueio::Login);

                    return $this->voltarAoLogin($request, $this->bloqueio->mensagem($usuario));
                }

                return back()->withErrors([$recuperacao ? 'codigo_recuperacao' : 'codigo' => 'Código inválido.']);
            }

            $pendencia->concluir($usuario);
            // O FormRequest e uma copia: o listener do Login le a requisicao global.
            request()->attributes->set(RegistroDeAcessos::VIA_DA_ENTRADA, 'senha+2fa');
            Auth::login($usuario);
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao validar a verificação em duas etapas');
        }
    }

    /** Conta bloqueada no meio do desafio: a mensagem do bloqueio; senao, a verificacao expirou. */
    private function motivoDaPendenciaInvalida(PendenciaDoisFatores $pendencia): string
    {
        $id = $pendencia->idPendente();
        $usuario = $id !== null ? Usuario::find($id) : null;

        return $usuario !== null && $usuario->estaBloqueado()
            ? $this->bloqueio->mensagem($usuario)
            : 'Sua verificação expirou. Entre com email e senha novamente.';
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
