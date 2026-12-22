<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\PlanoLimiteException;
use App\Modules\Tenant\Models\Plano;
use App\Support\PlanoVigente;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerificarPlano
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        // A licenca e da empresa em contexto, nao da rede: duas unidades da mesma
        // rede podem estar em planos diferentes. Com "Todas as empresas", vale a mais completa
        // da selecao (PlanoVigente::resolver) — para navegar e consultar.
        if (! $this->habilitado(PlanoVigente::resolver(), $feature)) {
            throw new PlanoLimiteException($feature);
        }

        // Gravar e na unidade do registro: com "Todas", a licenca da filial Pro nao pode
        // deixar a unidade do Gratis receber despesa, baixa ou venda.
        if (! $request->isMethodSafe()) {
            foreach ($this->unidadesDaEscrita($request) as $empresaId) {
                if (! $this->habilitado(PlanoVigente::daEmpresa($empresaId), $feature)) {
                    throw new PlanoLimiteException($feature);
                }
            }
        }

        return $next($request);
    }

    private function habilitado(?Plano $plano, string $feature): bool
    {
        if ($plano === null) {
            return false;
        }

        return match ($feature) {
            'estoque' => (bool) $plano->tem_estoque,
            'financeiro' => (bool) $plano->tem_financeiro,
            default => true,
        };
    }

    /**
     * As unidades em que a escrita cai: a escolhida no formulario (`empresa_id`) e a de cada
     * registro da rota (parcela, despesa...). O binding ja passou pelo escopo de rede/empresa.
     *
     * @return list<int>
     */
    private function unidadesDaEscrita(Request $request): array
    {
        $unidades = [];

        $escolhida = $request->input('empresa_id');
        if (is_numeric($escolhida) && (int) $escolhida > 0) {
            $unidades[] = (int) $escolhida;
        }

        foreach ($request->route()?->parameters() ?? [] as $parametro) {
            if ($parametro instanceof Model && $parametro->getAttribute('empresa_id') !== null) {
                $unidades[] = (int) $parametro->getAttribute('empresa_id');
            }
        }

        return array_values(array_unique($unidades));
    }
}
