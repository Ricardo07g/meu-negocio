<?php

declare(strict_types=1);

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Support\PendenciaDoisFatores;
use App\Modules\Seguranca\Services\{BloqueioDeConta, SuspensaoDeConta};
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    use TratamentoErros;

    public function showLoginForm(): View|RedirectResponse
    {
        try {
            return view('auth::login');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar página de login');
        }
    }

    /**
     * Login em duas etapas quando o usuario tem 2FA (ADR-0022): a senha certa NAO
     * autentica — so registra a pendencia na sessao e manda para o desafio. Sem
     * 2FA, segue direto como antes.
     *
     * Conta bloqueada por erros no codigo (BloqueioDeConta) so e revelada a quem acertou a
     * senha — quem erra ve o "Credenciais invalidas." de sempre — e nunca chega ao desafio.
     */
    public function login(LoginRequest $request, BloqueioDeConta $bloqueio): RedirectResponse
    {
        try {
            $credentials = $request->only('email', 'password');

            if (! Auth::validate($credentials)) {
                $existente = Auth::getLastAttempted();

                if ($existente instanceof Usuario) {
                    RegistroDeAcessos::tentativa($existente, DescricaoAtividade::SenhaIncorreta);
                } else {
                    RegistroDeAcessos::emailInexistente((string) $request->input('email'));
                }

                return back()->withErrors(['email' => 'Credenciais inválidas.'])->onlyInput('email');
            }

            /** @var Usuario $usuario */
            $usuario = Auth::getLastAttempted();

            if (! $usuario->ativo) {
                RegistroDeAcessos::tentativa($usuario, DescricaoAtividade::ContaInativa);

                return back()->withErrors(['email' => 'Sua conta está desativada.']);
            }

            if ($usuario->estaSuspenso()) {
                RegistroDeAcessos::tentativa($usuario, DescricaoAtividade::EntradaDeContaSuspensa);

                return back()->withErrors(['email' => SuspensaoDeConta::MENSAGEM]);
            }

            if ($usuario->estaBloqueado()) {
                return back()->withErrors(['email' => $bloqueio->mensagem($usuario)])->onlyInput('email');
            }

            Auth::getProvider()->rehashPasswordIfRequired($usuario, $credentials);

            $pendencia = new PendenciaDoisFatores($request->session());

            if ($usuario->temDoisFatoresAtivo()) {
                $pendencia->registrar($usuario);

                return redirect()->route('login.dois-fatores');
            }

            // Pendencia de outra conta no mesmo navegador nao sobrevive a um login completo.
            $pendencia->descartar();
            Auth::login($usuario);
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao realizar login');
        }
    }

    public function logout(Request $request): RedirectResponse
    {
        try {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('home');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao realizar logout');
        }
    }
}
