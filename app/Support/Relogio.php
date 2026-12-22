<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\{CarbonImmutable, CarbonInterface};

/**
 * O relogio do negocio: "hoje" e "agora" no fuso de quem usa o sistema (`app.fuso_local`).
 *
 * O app roda em UTC. Sem isto, `today()` vira o dia seguinte as 21h de Brasilia: o caixa de
 * hoje "some", a venda em dinheiro e recusada por "caixa fechado", a parcela que vence hoje
 * aparece vencida e o painel conta os agendamentos de amanha. Tres tipos de coluna, tres regras:
 *
 * - **Data do calendario** (`caixas.data`, `lancamentos.data`, `data_vencimento`, `vendas.data`):
 *   compare e grave com `hoje()`.
 * - **Instante em UTC** (`baixas.data`, `estornado_em`, `fechado_em`, `created_at`): grave com
 *   `now()` (UTC, como sempre); para filtrar por dia/mes local use `diaEmUtc()`/`mesEmUtc()`;
 *   para mostrar, `local()`.
 * - **Relogio de parede** (`agendamentos.inicio`/`fim`, gravados como digitados, sem fuso):
 *   compare com `parede()`.
 */
final class Relogio
{
    public static function fuso(): string
    {
        return (string) config('app.fuso_local', 'America/Sao_Paulo');
    }

    /** Agora, no fuso local. */
    public static function agora(): CarbonImmutable
    {
        return CarbonImmutable::now(self::fuso());
    }

    /** Hoje (`Y-m-d`), no calendario local. */
    public static function hoje(): string
    {
        return self::agora()->toDateString();
    }

    /**
     * Agora como relogio de parede (`Y-m-d H:i:s`, sem fuso), para comparar com colunas gravadas
     * como digitadas — o horario do agendamento.
     */
    public static function parede(): string
    {
        return self::agora()->format('Y-m-d H:i:s');
    }

    /**
     * O dia local como intervalo semiaberto [inicio, fim) em UTC, para colunas de instante.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function diaEmUtc(CarbonInterface|string $dia): array
    {
        return DiaLocal::intervaloUtc($dia, self::fuso());
    }

    /**
     * O mes local (do instante informado, ou o atual) como intervalo semiaberto [inicio, fim) em UTC.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function mesEmUtc(?CarbonInterface $referencia = null): array
    {
        $local = ($referencia ? CarbonImmutable::instance($referencia) : self::agora())
            ->setTimezone(self::fuso())
            ->startOfMonth();

        return [$local->utc(), $local->addMonthNoOverflow()->startOfMonth()->utc()];
    }

    /** Um instante gravado em UTC, no fuso local — para exibir. */
    public static function local(?CarbonInterface $instante): ?CarbonImmutable
    {
        return $instante === null ? null : CarbonImmutable::instance($instante)->setTimezone(self::fuso());
    }
}
