<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\{MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Requests\PedirAutorizacaoDeComputadorRequest;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Tela de pedido de autorizacao do computador (spec 2026-12-22, 8.5): para onde a barreira
 * `exigir.computador.autorizado` manda quem nao tem autorizacao valida neste navegador. A pessoa
 * comum pede e espera um Admin; o Admin recebe o link no proprio e-mail. A tela consulta a
 * situacao a cada 5 s e, aprovada, segue para onde a pessoa ia.
 */
class AutorizacaoDoComputadorController extends Controller
{
    /** Reenvios do link do Admin por hora (alem do limite de 1 por minuto da rota). */
    public function __construct(private readonly ComputadorAutorizado $computador) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        if ($this->liberado($usuario, $request)) {
            return redirect()->intended(route('dashboard'));
        }

        $ultima = $this->computador->ultima($usuario, $request);

        if ($usuario->ehAdminDoSistema()) {
            if ($ultima?->situacao !== SituacaoDaAutorizacao::Pendente) {
                // Ja ha o maximo de pedidos abertos em outros navegadores: o GET nao substitui nenhum.
                if (! $this->computador->temEspacoParaPedido($usuario)) {
                    return $this->tela($usuario, 'admin-sem-link', null);
                }

                $ultima = $this->computador->pedir($usuario, $request, null);
            }

            // O link sai na chegada e de novo quando o anterior venceu (recarregar com o link valendo
            // nao manda outro). Teto de links por hora no service.
            if (! $this->computador->linkValido($ultima) && ! $this->computador->enviarLinkAoAdmin($ultima)) {
                $request->session()->now('erro', ComputadorAutorizado::MSG_MUITOS_LINKS);
            }

            return $this->tela($usuario, $this->computador->linkValido($ultima->refresh()) ? 'admin' : 'admin-sem-link', $ultima);
        }

        return match (true) {
            $ultima?->situacao === SituacaoDaAutorizacao::Pendente => $this->tela($usuario, 'esperando', $ultima),
            $ultima?->situacao === SituacaoDaAutorizacao::Recusada => $this->tela($usuario, 'recusado', $ultima),
            default => $this->tela($usuario, 'pedir', $ultima),
        };
    }

    public function pedir(PedirAutorizacaoDeComputadorRequest $request): RedirectResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        if ($this->liberado($usuario, $request)) {
            return redirect()->intended(route('dashboard'));
        }

        // O Admin nao pede a outro Admin: a tela dele manda o link ao proprio e-mail.
        if ($usuario->ehAdminDoSistema()) {
            return redirect()->route('computador.autorizacao');
        }

        $pedido = $this->computador->pedir($usuario, $request, $request->nome());

        if ($pedido->wasRecentlyCreated) {
            $this->computador->avisarAdmins($pedido);
        }

        return redirect()->route('computador.autorizacao');
    }

    /** A consulta da tela (a cada 5 s). `destino` volta a esta tela, que segue para onde a pessoa ia. */
    public function situacao(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        if ($this->liberado($usuario, $request)) {
            return response()->json(['situacao' => 'aprovada', 'destino' => route('computador.autorizacao')]);
        }

        $ultima = $this->computador->ultima($usuario, $request);
        $situacao = match (true) {
            $ultima === null => 'nenhuma',
            $ultima->estaVencida() => SituacaoDaAutorizacao::Encerrada->value,
            default => $ultima->situacao->value,
        };

        return response()->json(['situacao' => $situacao, 'destino' => null]);
    }

    /** O Admin pede um link novo (o anterior deixa de valer). */
    public function reenviar(Request $request): RedirectResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        abort_unless($usuario->ehAdminDoSistema(), 403);

        if ($this->liberado($usuario, $request)) {
            return redirect()->intended(route('dashboard'));
        }

        // Um por minuto, com aviso na propria tela (o throttle da rota daria a pagina crua de 429).
        $porMinuto = "computador-reenvio-minuto:{$usuario->getKey()}";
        if (RateLimiter::tooManyAttempts($porMinuto, 1)) {
            return redirect()->route('computador.autorizacao')->with('erro', ComputadorAutorizado::MSG_ESPERE_UM_MINUTO);
        }
        RateLimiter::hit($porMinuto, 60);

        // O teto por hora e o mesmo da chegada a tela (`ComputadorAutorizado::LINKS_POR_HORA`).
        $pedido = $this->computador->pedir($usuario, $request, null);

        if (! $this->computador->enviarLinkAoAdmin($pedido)) {
            return redirect()->route('computador.autorizacao')->with('erro', ComputadorAutorizado::MSG_MUITOS_LINKS);
        }

        return redirect()->route('computador.autorizacao')->with('sucesso', 'Enviamos um novo link para o seu e-mail.');
    }

    private function liberado(Usuario $usuario, Request $request): bool
    {
        return ! $this->computador->exigido($usuario) || $this->computador->autorizacaoValida($usuario, $request) !== null;
    }

    private function tela(Usuario $usuario, string $estado, ?AutorizacaoDeComputador $autorizacao): View
    {
        $fuso = (string) config('auditoria.fuso');
        $decididaPor = $autorizacao?->decidida_por_id
            ? Usuario::withoutGlobalScopes()->where('rede_id', $usuario->rede_id)->find($autorizacao->decidida_por_id)
            : null;

        return view('seguranca::computador-autorizacao', [
            'estado' => $estado,
            'primeiroNome' => Str::of((string) $usuario->nome)->squish()->before(' ')->toString(),
            'autorizacao' => $autorizacao,
            'motivo' => $estado === 'pedir' ? $this->motivo($autorizacao, $fuso) : null,
            'decididaPor' => $decididaPor?->nome,
            'emailMascarado' => $this->mascarar((string) $usuario->email),
            'fuso' => $fuso,
        ]);
    }

    /** Por que o computador precisa de um pedido novo (a frase acima do titulo). */
    private function motivo(?AutorizacaoDeComputador $autorizacao, string $fuso): ?string
    {
        if ($autorizacao === null) {
            return null;
        }

        if ($autorizacao->estaVencida()) {
            $ultimoDia = CarbonImmutable::instance($autorizacao->expira_em)->setTimezone($fuso)->subDay();

            return 'A autorização deste computador venceu em '.$ultimoDia->format('d/m').'.';
        }

        return match ($autorizacao->motivo_encerramento) {
            MotivoDoEncerramento::Revogada => 'A autorização deste computador foi revogada.',
            MotivoDoEncerramento::PrazoAlterado => 'O Admin mudou o prazo das autorizações: peça de novo.',
            MotivoDoEncerramento::Vencida => 'A autorização deste computador venceu.',
            default => null,
        };
    }

    /** "r•••••@empresa.com.br": o bastante para a pessoa reconhecer o proprio e-mail. */
    private function mascarar(string $email): string
    {
        [$local, $dominio] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••••@'.$dominio;
    }
}
