<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\PlanoLimiteException;
use App\Modules\Tenant\Models\{Empresa, Plano};
use App\Support\{ContextoEmpresa, PlanoVigente};
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A licenca e da EMPRESA, nao da rede (ADR-0013): duas unidades da mesma rede podem estar em
 * planos diferentes. Tres regras, nesta ordem:
 *
 * 1. "Todas as empresas" com planos misturados: a tela do recurso passa a operar na unidade
 *    licenciada (a padrao do usuario, se for uma delas), com um aviso — como o Caixa Diario ja
 *    fazia ao escolher uma unidade. Assim listagem, criacao e Caixa nunca caem na unidade sem o
 *    recurso. Com todas licenciadas, nada muda: a listagem soma as unidades.
 * 2. O plano em vigor tem o recurso.
 * 3. Cada unidade que o pedido alcanca tem o recurso: a do registro da rota (inclusive em leitura —
 *    o recibo ou o extrato de uma unidade sem licenca nao abre por link direto) e, em escrita, a
 *    escolhida no formulario (`empresa_id`), que tambem precisa estar entre as do usuario.
 */
class VerificarPlano
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (ContextoEmpresa::resolver() === null) {
            $this->operarNaUnidadeLicenciada($feature);
        }

        if (! $this->habilitado(PlanoVigente::resolver(), $feature)) {
            throw new PlanoLimiteException($feature);
        }

        $acessiveis = array_map('intval', (array) session('empresas_atuais', []));

        foreach ($this->unidadesAlcancadas($request) as $empresaId) {
            if (! in_array($empresaId, $acessiveis, true)
                || ! $this->habilitado(PlanoVigente::daEmpresa($empresaId), $feature)) {
                throw new PlanoLimiteException($feature);
            }
        }

        return $next($request);
    }

    /**
     * Sem unidade em contexto e com parte da selecao fora da licenca, fixa o contexto numa unidade
     * licenciada. Sem nenhuma licenciada, nao mexe: a regra 2 recusa.
     */
    private function operarNaUnidadeLicenciada(string $feature): void
    {
        $selecionadas = array_map('intval', (array) session('empresas_atuais', []));

        if (count($selecionadas) < 2) {
            return;
        }

        $unidades = Empresa::with('plano')->whereIn('id', $selecionadas)->orderBy('id')->get();
        $licenciadas = $unidades->filter(fn (Empresa $e): bool => $this->habilitado($e->plano, $feature));

        if ($licenciadas->isEmpty() || $licenciadas->count() === $unidades->count()) {
            return;
        }

        $padrao = (int) auth()->user()?->empresa_id;
        $escolhida = $licenciadas->firstWhere('id', $padrao) ?? $licenciadas->first();

        session(['empresa_contexto_atual' => (int) $escolhida->id]);

        $semRecurso = $unidades->diffKeys($licenciadas)->pluck('nome')->join(', ', ' e ');
        session()->now('info', "Mostrando {$escolhida->nome}: {$this->nomeDoRecurso($feature)} não faz parte do plano de {$semRecurso}.");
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

    private function nomeDoRecurso(string $feature): string
    {
        return match ($feature) {
            'estoque' => 'o estoque',
            'financeiro' => 'o financeiro',
            default => 'este recurso',
        };
    }

    /**
     * As unidades que o pedido alcanca: a de cada registro da rota (o binding ja passou pelo escopo
     * de rede/empresa) e, em escrita, a escolhida no formulario — normalizada como os controllers
     * a leem (`(int) $request->empresa_id`), para nao haver valor que o controller aceite e esta
     * checagem ignore.
     *
     * @return list<int>
     */
    private function unidadesAlcancadas(Request $request): array
    {
        $unidades = [];

        foreach ($request->route()?->parameters() ?? [] as $parametro) {
            if ($parametro instanceof Model && $parametro->getAttribute('empresa_id') !== null) {
                $unidades[] = (int) $parametro->getAttribute('empresa_id');
            }
        }

        if (! $request->isMethodSafe() && $request->filled('empresa_id')) {
            $escolhida = $request->input('empresa_id');
            $unidades[] = is_scalar($escolhida) ? (int) $escolhida : 0;
        }

        return array_values(array_unique($unidades));
    }
}
