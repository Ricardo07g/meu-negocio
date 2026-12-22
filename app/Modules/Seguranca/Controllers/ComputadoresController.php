<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\SituacaoDaAutorizacao;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Carbon\CarbonImmutable;
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\View\View;

/**
 * Seguranca > Computadores (spec 2026-12-22, 8.8): os pedidos esperando, quem esta autorizado e o
 * historico. So o Admin da rede (Policy). Aprovar passa por "confirme que e voce" (e dar acesso,
 * como criar usuario); recusar e revogar tiram acesso e so pedem a confirmacao do `data-confirm`.
 */
class ComputadoresController extends Controller
{
    use TratamentoErros;

    private const ABAS = ['pedidos', 'autorizados', 'encerrados'];

    public function __construct(private readonly ComputadorAutorizado $computador) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', AutorizacaoDeComputador::class);

        /** @var Usuario $usuario */
        $usuario = $request->user();
        $redeId = (int) $usuario->rede_id;
        $aba = in_array($request->query('aba'), self::ABAS, true) ? (string) $request->query('aba') : 'pedidos';

        $consultas = [
            'pedidos' => fn () => $this->computador->pedidosPendentes($redeId)->latest('pedida_em')->latest('id'),
            'autorizados' => fn () => AutorizacaoDeComputador::query()
                ->where('rede_id', $redeId)
                ->where('situacao', SituacaoDaAutorizacao::Aprovada->value)
                ->where('expira_em', '>', now())
                ->orderBy('expira_em'),
            'encerrados' => fn () => AutorizacaoDeComputador::query()
                ->where('rede_id', $redeId)
                ->where(fn ($q) => $q->whereIn('situacao', [SituacaoDaAutorizacao::Recusada->value, SituacaoDaAutorizacao::Encerrada->value])
                    ->orWhere(fn ($v) => $v->where('situacao', SituacaoDaAutorizacao::Aprovada->value)->where('expira_em', '<=', now())))
                // Pela data que a aba mostra: o vencimento (aprovada que venceu) ou o encerramento/recusa.
                ->orderByRaw('COALESCE(CASE WHEN situacao = ? THEN expira_em END, encerrada_em, decidida_em, updated_at) DESC', [SituacaoDaAutorizacao::Aprovada->value])
                ->latest('id'),
        ];

        $itens = $consultas[$aba]()
            ->with(['usuario' => fn ($q) => $q->withTrashed()->with('roles'), 'decididaPor' => fn ($q) => $q->withTrashed(), 'encerradaPor' => fn ($q) => $q->withTrashed()])
            ->paginate(20)
            ->withQueryString();

        return view('seguranca::computadores', [
            'aba' => $aba,
            'itens' => $itens,
            'totalPedidos' => $consultas['pedidos']()->count(),
            'totalAutorizados' => $consultas['autorizados']()->count(),
            'itemLigado' => (bool) $usuario->rede->computador_autorizado,
            'meses' => (int) ($usuario->rede->computador_autorizado_meses ?? 3),
            'fuso' => (string) config('auditoria.fuso'),
            'hoje' => CarbonImmutable::now((string) config('auditoria.fuso'))->startOfDay(),
            'emUso' => fn (AutorizacaoDeComputador $a): bool => $this->computador->ehONavegadorEmUso($a, $usuario, $request),
        ]);
    }

    public function aprovar(Request $request, AutorizacaoDeComputador $autorizacao): RedirectResponse|JsonResponse
    {
        try {
            $this->authorize('aprovar', $autorizacao);
            $this->computador->aprovar($autorizacao, $this->autor($request));
            $autorizacao->refresh();

            $valeAte = CarbonImmutable::instance($autorizacao->expira_em ?? now())->setTimezone((string) config('auditoria.fuso'))->subDay();

            return back()->with('sucesso', sprintf('Computador de %s autorizado até %s.', $this->nomeDe($autorizacao), $valeAte->format('d/m/Y')));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao aprovar o computador');
        }
    }

    public function recusar(Request $request, AutorizacaoDeComputador $autorizacao): RedirectResponse|JsonResponse
    {
        try {
            $this->authorize('recusar', $autorizacao);
            $this->computador->recusar($autorizacao, $this->autor($request));

            return back()->with('sucesso', sprintf('Pedido de %s recusado.', $this->nomeDe($autorizacao)));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao recusar o computador');
        }
    }

    public function revogar(Request $request, AutorizacaoDeComputador $autorizacao): RedirectResponse|JsonResponse
    {
        try {
            $this->authorize('revogar', $autorizacao);
            $this->computador->revogar($autorizacao, $this->autor($request), $request);

            return back()->with('sucesso', sprintf('Computador de %s revogado. Na próxima ação, ele pede autorização de novo.', $this->nomeDe($autorizacao)));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao revogar o computador');
        }
    }

    /** O total do sino (consulta leve, a cada 60 s). */
    public function pendentes(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AutorizacaoDeComputador::class);

        return response()->json(['total' => $this->computador->pedidosPendentes((int) $this->autor($request)->rede_id)->count()]);
    }

    private function autor(Request $request): Usuario
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        return $usuario;
    }

    private function nomeDe(AutorizacaoDeComputador $autorizacao): string
    {
        return (string) (Usuario::withTrashed()->find($autorizacao->usuario_id)->nome ?? 'pessoa excluída');
    }
}
