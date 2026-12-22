<?php

declare(strict_types=1);

namespace App\Support;

use App\Modules\Tenant\Models\{Empresa, Plano};

/**
 * Resolve a licenca (plano) da empresa em que o usuario esta operando agora.
 *
 * O plano e da EMPRESA, nao da rede — uma unidade pode estar no Gratis enquanto outra
 * da mesma rede esta no Pro. Toda checagem de feature flag ou limite passa por aqui.
 *
 * A cadeia de resolucao espelha `ContextoEmpresa` com o mesmo fallback ja usado em
 * Venda, Agenda, FormaPagamento e Conta: contexto vigente > empresa default do usuario.
 */
class PlanoVigente
{
    public static function empresaId(): ?int
    {
        $contexto = ContextoEmpresa::resolver();

        if ($contexto !== null) {
            return $contexto;
        }

        $default = auth()->user()?->empresa_id;

        return $default !== null ? (int) $default : null;
    }

    public static function empresa(): ?Empresa
    {
        $id = self::empresaId();

        return $id === null ? null : Empresa::with('plano')->find($id);
    }

    /**
     * O plano que liga os recursos (menu, painel, rotas `verificar.plano`).
     *
     * Com UMA unidade em contexto, e o dela. Com "Todas as empresas" nao ha "a" unidade: vale o
     * plano mais completo entre as selecionadas — senao quem paga o Pro numa filial perdia o
     * financeiro so por a unidade padrao estar no Gratis (e o contrario liberava o Pro pela
     * unidade padrao, por acaso). Ao abrir a tela do recurso com planos misturados, o
     * `VerificarPlano` fixa o contexto na unidade licenciada, e confere a unidade de cada registro.
     */
    public static function resolver(): ?Plano
    {
        if (ContextoEmpresa::resolver() !== null) {
            return self::empresa()?->plano;
        }

        $selecionadas = array_map('intval', (array) session('empresas_atuais', []));

        if (count($selecionadas) < 2) {
            return self::empresa()?->plano;
        }

        return Empresa::with('plano')
            ->whereIn('id', $selecionadas)
            ->get()
            ->pluck('plano')
            ->filter()
            ->sortByDesc(fn (Plano $plano): int => self::recursos($plano))
            ->first() ?? self::empresa()?->plano;
    }

    /**
     * O plano de uma unidade especifica da rede (null se ela nao existir na rede). Nao confere se o
     * usuario alcanca a unidade: quem chama confere (`VerificarPlano` exige `empresas_atuais`).
     */
    public static function daEmpresa(int $empresaId): ?Plano
    {
        return Empresa::with('plano')->find($empresaId)?->plano;
    }

    private static function recursos(Plano $plano): int
    {
        return (int) $plano->tem_financeiro + (int) $plano->tem_estoque;
    }
}
