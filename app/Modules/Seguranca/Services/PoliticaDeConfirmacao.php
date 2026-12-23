<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Http\Request;

/**
 * Onde e como a rede pede "Confirme que e voce" (ADR-0038). Por padrao nao pede nada: o Admin liga o
 * item "Confirmacao de identidade" e escolhe as partes, o metodo e a validade do codigo. Desligado, o
 * metodo e a validade valem os padroes — e sao eles que as excecoes sempre ligadas usam.
 */
final class PoliticaDeConfirmacao
{
    /** Confirmar com a senha vale sempre 5 minutos: o codigo do celular e o caminho que compensa. */
    public const MINUTOS_DA_SENHA = 5;

    public const MINUTOS_PADRAO = 15;

    /** @var list<int> */
    public const VALIDADES = [15, 30, 60];

    public function ligada(?Rede $rede): bool
    {
        return (bool) $rede?->confirmacao_ligada;
    }

    /** Ligada e com pelo menos uma das partes marcada: a acao que toca duas partes pede por qualquer uma. */
    public function exige(?Rede $rede, ParteDaConfirmacao ...$partes): bool
    {
        if ($rede === null || ! $this->ligada($rede)) {
            return false;
        }

        foreach ($partes as $parte) {
            if ((bool) $rede->getAttribute($parte->coluna())) {
                return true;
            }
        }

        return false;
    }

    public function metodo(?Rede $rede): MetodoDeConfirmacao
    {
        if ($rede === null || ! $this->ligada($rede)) {
            return MetodoDeConfirmacao::SenhaOuCodigo;
        }

        return MetodoDeConfirmacao::tryFrom((string) $rede->confirmacao_metodo) ?? MetodoDeConfirmacao::SenhaOuCodigo;
    }

    /** "15 minutos", "30 minutos", "1 hora": como a tela, a janela e a trilha dizem a validade. */
    public static function rotuloDosMinutos(int $minutos): string
    {
        return $minutos === 60 ? '1 hora' : "{$minutos} minutos";
    }

    /** A parte esta marcada com "so o codigo do app": sem 2FA, a pessoa nao faz a acao. */
    public function soCodigoEm(?Rede $rede, ParteDaConfirmacao $parte): bool
    {
        return $this->exige($rede, $parte) && $this->metodo($rede) === MetodoDeConfirmacao::SoCodigo;
    }

    public function minutosDoCodigo(?Rede $rede): int
    {
        if ($rede === null || ! $this->ligada($rede)) {
            return self::MINUTOS_PADRAO;
        }

        $minutos = (int) $rede->confirmacao_minutos;

        return in_array($minutos, self::VALIDADES, true) ? $minutos : self::MINUTOS_PADRAO;
    }

    /**
     * As partes que a acao toca. Na gestao de usuarios, o alvo Admin (ou dar o perfil Admin a alguem)
     * e a parte "Contas de Admin"; o resto e "Gestao de usuarios".
     *
     * @return list<ParteDaConfirmacao>
     */
    public function partesDaAcao(Request $request, ParteDaConfirmacao $declarada): array
    {
        if ($declarada !== ParteDaConfirmacao::GestaoDeUsuarios) {
            return [$declarada];
        }

        $alvo = $request->route('usuario');

        if ($alvo instanceof Usuario && $alvo->ehAdminDoSistema()) {
            return [ParteDaConfirmacao::ContasDeAdmin];
        }

        $papel = $request->input('papel');

        return is_string($papel) && PerfilAcesso::nomeReservado($papel)
            ? [ParteDaConfirmacao::GestaoDeUsuarios, ParteDaConfirmacao::ContasDeAdmin]
            : [ParteDaConfirmacao::GestaoDeUsuarios];
    }
}
