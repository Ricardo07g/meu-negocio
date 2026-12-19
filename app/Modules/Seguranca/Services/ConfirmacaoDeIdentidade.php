<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Enums\ResultadoConfirmacao;
use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Hash, Log, RateLimiter};
use Symfony\Component\HttpFoundation\Response;

/**
 * "Confirme que e voce" (GuardaBot parte 2, fase B): janela de N minutos por sessao,
 * com codigo do 2FA (ou de recuperacao) ou a senha, e limite de tentativas. A Task de
 * risco usa `exigir()` para forcar a confirmacao; o middleware `confirmar.identidade`
 * usa `valida()` nas rotas criticas.
 */
class ConfirmacaoDeIdentidade
{
    public const CHAVE_CONFIRMADA_EM = 'seguranca.identidade_confirmada_em';

    public const CHAVE_EXIGIDA = 'seguranca.confirmacao_exigida';

    public const CHAVE_DESTINO = 'seguranca.identidade_destino';

    public const CHAVE_DESTINO_REPETIR = 'seguranca.identidade_destino_repetir';

    public function __construct(
        private DoisFatoresService $doisFatores,
    ) {}

    public function valida(Request $request): bool
    {
        $session = $request->session();

        if ($this->exigida($request)) {
            return false;
        }

        $em = $session->get(self::CHAVE_CONFIRMADA_EM);

        return is_int($em) && now()->timestamp - $em <= $this->minutos() * 60;
    }

    /** Forca a confirmacao na proxima rota critica, mesmo dentro da janela. */
    public function exigir(Request $request): void
    {
        $request->session()->put(self::CHAVE_EXIGIDA, true);
    }

    public function exigida(Request $request): bool
    {
        return (bool) $request->session()->get(self::CHAVE_EXIGIDA, false);
    }

    public function metodo(Usuario $usuario): string
    {
        return $usuario->temDoisFatoresAtivo() ? 'codigo' : 'senha';
    }

    /**
     * Rotas que nunca pedem confirmacao, venha o pedido de onde vier: a propria tela, o
     * logout e a verificacao de e-mail. Sem isso, a exigencia vira laco de redirecionamento.
     */
    public function rotaLivre(Request $request): bool
    {
        return $request->routeIs('identidade.*', 'logout', 'verificacao.*');
    }

    /**
     * A resposta unica de "confirme que e voce": guarda para onde a pessoa ia e a manda
     * para a tela (JSON: 423 com o endereco da tela). Usada pelo `confirmar.identidade`,
     * pelo `verificar.conta` (confirmacao exigida por risco) e pela resposta do app ao GuardaBot.
     */
    public function pedir(Request $request): Response
    {
        $this->guardarDestino($request);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Confirme sua identidade para continuar.',
                'confirmar_url' => route('identidade.confirmar'),
            ], 423);
        }

        return redirect()->route('identidade.confirmar');
    }

    /**
     * Em GET de tela guarda a URL atual; em GET por AJAX/JSON e nos demais metodos, a
     * pagina anterior (a tela que fez a chamada ou onde o formulario estava) — voltar
     * para a URL de uma chamada JSON mostraria o JSON cru.
     */
    public function guardarDestino(Request $request): void
    {
        $leitura = $request->isMethod('GET');
        $url = $leitura && ! $request->expectsJson() ? $request->fullUrl() : url()->previous();

        if ($url === route('identidade.confirmar') || $url === route('identidade.confirmar.enviar')) {
            return;
        }

        $request->session()->put(self::CHAVE_DESTINO, $url);
        $request->session()->put(self::CHAVE_DESTINO_REPETIR, ! $leitura);
    }

    /** So devolve destino do proprio site (nunca um endereco externo). */
    public function destino(Request $request): ?string
    {
        $url = $request->session()->get(self::CHAVE_DESTINO);

        if (! is_string($url) || parse_url($url, PHP_URL_HOST) !== $request->getHost()) {
            return null;
        }

        return $url;
    }

    public function destinoEraAcao(Request $request): bool
    {
        return (bool) $request->session()->get(self::CHAVE_DESTINO_REPETIR, false);
    }

    public function tentar(Request $request, Usuario $usuario, string $valor): ResultadoConfirmacao
    {
        $chave = 'confirmacao-identidade:'.$usuario->getKey();
        $limite = (int) config('seguranca.confirmacao_identidade.tentativas', 5);

        if (RateLimiter::tooManyAttempts($chave, $limite)) {
            return ResultadoConfirmacao::Aguardar;
        }

        if ($this->confere($usuario, $valor)) {
            $request->session()->put(self::CHAVE_CONFIRMADA_EM, now()->timestamp);
            $request->session()->forget(self::CHAVE_EXIGIDA);
            RateLimiter::clear($chave);

            activity('acessos')
                ->performedOn($usuario)
                ->causedBy($usuario)
                ->log(DescricaoAtividade::IdentidadeConfirmada->value);

            return ResultadoConfirmacao::Confirmada;
        }

        $erros = RateLimiter::hit($chave, (int) config('seguranca.confirmacao_identidade.decaimento_segundos', 600));

        Log::channel(config('seguranca.log_canal'))->warning('Confirmação de identidade recusada', [
            'evento' => 'seguranca.identidade_recusada',
            'usuario_id' => $usuario->getKey(),
        ]);

        activity('acessos')
            ->performedOn($usuario)
            ->causedBy($usuario)
            ->log(DescricaoAtividade::IdentidadeRecusada->value);

        return $erros >= $limite ? $this->estourar($usuario) : ResultadoConfirmacao::Recusada;
    }

    /** Minutos (arredondados para cima, minimo 1) ate o limite de tentativas liberar. */
    public function minutosParaTentarDeNovo(Usuario $usuario): int
    {
        $segundos = RateLimiter::availableIn('confirmacao-identidade:'.$usuario->getKey());

        return max(1, (int) ceil($segundos / 60));
    }

    private function confere(Usuario $usuario, string $valor): bool
    {
        if ($this->metodo($usuario) === 'senha') {
            return Hash::check($valor, (string) $usuario->password);
        }

        // Mesma decisao do desafio do login: codigo de recuperacao tem o formato XXXXX-XXXXX.
        return str_contains($valor, '-')
            ? $this->doisFatores->usarCodigoRecuperacao($usuario, $valor)
            : $this->doisFatores->verificarCodigo($usuario, $valor);
    }

    private function estourar(Usuario $usuario): ResultadoConfirmacao
    {
        Log::channel(config('seguranca.log_canal'))->warning('Confirmação de identidade: tentativas esgotadas', [
            'evento' => 'seguranca.identidade_estourada',
            'usuario_id' => $usuario->getKey(),
        ]);

        // A sessao de quem estourou e encerrada pelo chamador ao receber `Estourada`: um ouvinte
        // que falhe (ou nem consiga ser montado) nao pode impedir isso.
        try {
            event(new ConfirmacaoDeIdentidadeEstourada((int) $usuario->getKey(), (int) $usuario->rede_id));
        } catch (\Throwable $e) {
            report($e);
        }

        return ResultadoConfirmacao::Estourada;
    }

    private function minutos(): int
    {
        return (int) config('seguranca.confirmacao_identidade.minutos', 15);
    }
}
