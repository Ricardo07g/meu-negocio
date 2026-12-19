<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\{CarbonImmutable, CarbonInterface};

/**
 * O "dia" de quem usa o sistema, no fuso dele — o app roda em UTC e `created_at` e
 * gravado em UTC. Filtrar com `whereDate(created_at, ...)` cortaria o dia as 21h de
 * Brasilia; aqui as bordas sao meia-noite local convertidas para UTC.
 *
 * O intervalo e semiaberto: [inicio, fim) — `>= inicio` e `< fim`. Num fuso com horario
 * de verao o dia pode ter 23 ou 25 horas, e o calculo acompanha.
 *
 * O fuso e obrigatorio e vem sempre da configuracao de quem chama (`ia.fuso`,
 * `auditoria.fuso`): nao ha padrao aqui, para nao existir uma segunda fonte da verdade.
 */
final class DiaLocal
{
    /**
     * @param  CarbonInterface|string  $dia  um instante (vale o dia em que ele cai no fuso) ou
     *                                       uma data `Y-m-d` (o dia do calendario no fuso)
     * @param  string  $fuso  o fuso configurado de quem chama
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} [inicio, inicio do dia seguinte), em UTC
     *
     * @throws \InvalidArgumentException data em texto fora do formato `Y-m-d` ou inexistente
     */
    public static function intervaloUtc(CarbonInterface|string $dia, string $fuso): array
    {
        $local = $dia instanceof CarbonInterface
            ? CarbonImmutable::instance($dia)->setTimezone($fuso)
            : self::data($dia, $fuso);

        $inicio = $local->startOfDay();

        return [$inicio->utc(), $inicio->addDay()->startOfDay()->utc()];
    }

    private static function data(string $dia, string $fuso): CarbonImmutable
    {
        $data = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $dia, $fuso)
            : null;

        // `createFromFormat` aceita 30/02 rolando para marco; o dia tem que existir.
        if (! $data instanceof CarbonImmutable || $data->format('Y-m-d') !== $dia) {
            throw new \InvalidArgumentException("Dia inválido: \"{$dia}\" (use AAAA-MM-DD).");
        }

        return $data;
    }
}
