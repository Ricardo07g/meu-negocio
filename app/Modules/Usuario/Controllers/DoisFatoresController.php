<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Enums\ResultadoCodigo;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, ResultadoConfirmacao};
use App\Modules\Seguranca\Services\{ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Requests\{CodigoDoisFatoresRequest, ConfirmarDoisFatoresRequest};
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\{Auth, RateLimiter};

/**
 * 2FA (ADR-0022): self-service na aba Seguranca do Meu Perfil + as duas
 * acao do Admin de redefinir o de um usuario (exigir na rede mora em Seguranca > Configuracoes).
 */
class DoisFatoresController extends Controller
{
    use TratamentoErros;

    public const MSG_RECUPERACAO_INVALIDO = 'Código de recuperação inválido ou já usado.';

    public function __construct(
        private DoisFatoresService $service,
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    /** Sem senha aqui: ela e pedida na confirmacao, quando o 2FA passa a valer. */
    public function iniciar(Request $request): RedirectResponse
    {
        try {
            $this->service->iniciar($request->user());

            return $this->voltarParaSeguranca();
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao iniciar a verificação em duas etapas');
        }
    }

    public function confirmar(ConfirmarDoisFatoresRequest $request): RedirectResponse
    {
        try {
            $codigos = $this->service->confirmar($request->user(), (string) $request->input('codigo'));

            // Sessoes abertas so com a senha (outro computador, aparelho perdido) caem;
            // esta continua — o `auth.session` regrava o hash nela ao fim do request.
            Auth::logoutOtherDevices((string) $request->input('senha_2fa'));

            return $this->voltarParaSeguranca()
                ->with('sucesso', 'Verificação em duas etapas ativada.')
                ->with('codigos_recuperacao', $codigos);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao confirmar a verificação em duas etapas');
        }
    }

    public function regenerarCodigos(CodigoDoisFatoresRequest $request): RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            if (($recusa = $this->recusaDoSegundoFator($request, $usuario)) !== null) {
                return $recusa;
            }

            $codigos = $this->service->regenerarCodigos($usuario);

            return $this->voltarParaSeguranca()
                ->with('sucesso', 'Novos códigos gerados. Os anteriores deixaram de valer.')
                ->with('codigos_recuperacao', $codigos);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao gerar códigos de recuperação');
        }
    }

    public function desativar(CodigoDoisFatoresRequest $request): RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();
            // A rede exigindo, recusa antes do codigo: nem gasta o passo, nem conta erro.
            $this->service->garantirQuePodeDesativar($usuario);

            if (($recusa = $this->recusaDoSegundoFator($request, $usuario)) !== null) {
                return $recusa;
            }

            $this->service->desativar($usuario);

            return $this->voltarParaSeguranca()->with('sucesso', 'Verificação em duas etapas desativada.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao desativar a verificação em duas etapas');
        }
    }

    public function redefinir(Usuario $usuario): RedirectResponse
    {
        try {
            $this->authorize('redefinirDoisFatores', $usuario);
            $this->service->redefinir($usuario);

            return redirect()->route('usuarios.edit', $usuario)
                ->with('sucesso', 'Verificação em duas etapas redefinida. O usuário pode configurá-la de novo no próximo acesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao redefinir a verificação em duas etapas');
        }
    }

    /**
     * Confere o codigo do app (ou o de recuperacao, no desligar). Certo: zera o contador e devolve
     * null. Ja usado: recusa sem contar. Errado: conta no bloqueio de 5 (ADR-0031) e o 5o encerra a
     * sessao.
     */
    private function recusaDoSegundoFator(CodigoDoisFatoresRequest $request, Usuario $usuario): ?RedirectResponse
    {
        $recuperacao = $request->porRecuperacao();
        $campo = $recuperacao ? 'codigo_recuperacao' : 'codigo_2fa';

        $resultado = $recuperacao
            ? ($this->service->usarCodigoRecuperacao($usuario, $request->valor()) ? ResultadoCodigo::Valido : ResultadoCodigo::Invalido)
            : $this->service->conferirCodigo($usuario, $request->valor());

        if ($resultado === ResultadoCodigo::Valido) {
            RateLimiter::clear(ConfirmacaoDeIdentidade::chaveDasTentativas($usuario));

            return null;
        }

        if ($resultado === ResultadoCodigo::JaUsado) {
            return $this->voltarParaSeguranca()->withErrors([$campo => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO], $request->bag());
        }

        if ($this->confirmacao->registrarErroDeCodigo($usuario, OrigemDoBloqueio::Confirmacao) === ResultadoConfirmacao::Estourada) {
            return $this->confirmacao->encerrarPorBloqueio($request, $usuario, OrigemDoBloqueio::Confirmacao);
        }

        return $this->voltarParaSeguranca()
            ->withErrors([$campo => $recuperacao ? self::MSG_RECUPERACAO_INVALIDO : ConfiguracoesDeSeguranca::MSG_CODIGO_INVALIDO], $request->bag())
            ->with('restantes_2fa', $this->confirmacao->tentativasRestantes($usuario));
    }

    private function voltarParaSeguranca(): RedirectResponse
    {
        return redirect()->route('perfil.index', ['aba' => 'seguranca']);
    }
}
