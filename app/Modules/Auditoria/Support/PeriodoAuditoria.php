<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use Carbon\{CarbonImmutable, CarbonInterface};

/**
 * O periodo (de dias inteiros, inclusive nas duas pontas) que a tela da auditoria mostra:
 * datas `Y-m-d` no fuso da auditoria e o "hoje" desse mesmo fuso, que e o teto. Conhece os
 * atalhos (Hoje, Esta semana...), anda para o periodo vizinho e se descreve para a tela.
 * A semana comeca na segunda.
 */
final readonly class PeriodoAuditoria
{
    private const ATALHOS = [
        'hoje' => 'Hoje',
        'ontem' => 'Ontem',
        'semana' => 'Esta semana',
        'semana_passada' => 'Semana passada',
        '7_dias' => 'Últimos 7 dias',
        'mes' => 'Este mês',
        'mes_passado' => 'Mês passado',
        '30_dias' => 'Últimos 30 dias',
    ];

    public function __construct(
        public string $de,
        public string $ate,
        public string $hoje,
    ) {}

    /**
     * Os atalhos do seletor, nesta ordem, para o "hoje" dado.
     *
     * @return array<string, self>
     */
    public static function atalhos(string $hoje): array
    {
        $h = CarbonImmutable::parse($hoje);
        $segunda = $h->startOfWeek(CarbonInterface::MONDAY);
        $mes = $h->startOfMonth();
        $mesPassado = $mes->subMonth();

        return [
            'hoje' => new self($hoje, $hoje, $hoje),
            'ontem' => new self(self::d($h->subDay()), self::d($h->subDay()), $hoje),
            'semana' => new self(self::d($segunda), $hoje, $hoje),
            'semana_passada' => new self(self::d($segunda->subWeek()), self::d($segunda->subDay()), $hoje),
            '7_dias' => new self(self::d($h->subDays(6)), $hoje, $hoje),
            'mes' => new self(self::d($mes), $hoje, $hoje),
            'mes_passado' => new self(self::d($mesPassado), self::d($mesPassado->endOfMonth()), $hoje),
            '30_dias' => new self(self::d($h->subDays(29)), $hoje, $hoje),
        ];
    }

    public static function rotuloDoAtalho(string $chave): string
    {
        return self::ATALHOS[$chave] ?? 'Período';
    }

    /** Chave do atalho que este periodo e exatamente, ou null (intervalo livre). */
    public function atalho(): ?string
    {
        foreach (self::atalhos($this->hoje) as $chave => $periodo) {
            if ($periodo->de === $this->de && $periodo->ate === $this->ate) {
                return $chave;
            }
        }

        return null;
    }

    public function umDia(): bool
    {
        return $this->de === $this->ate;
    }

    /** Quantos dias o periodo cobre, contando o primeiro e o ultimo. */
    public function dias(): int
    {
        return (int) CarbonImmutable::parse($this->de)->diffInDays(CarbonImmutable::parse($this->ate)) + 1;
    }

    /**
     * O periodo vizinho para tras: semana inteira -> semana anterior inteira; mes inteiro ->
     * mes civil anterior inteiro; senao, o mesmo numero de dias imediatamente antes.
     */
    public function anterior(): self
    {
        $de = CarbonImmutable::parse($this->de);

        if ($this->ehSemana()) {
            return $this->cortado($de->subWeek(), $de->subDay());
        }

        if ($this->ehMes()) {
            $mes = $de->subMonth();

            return $this->cortado($mes, $mes->endOfMonth());
        }

        $dias = $this->dias();

        return $this->cortado($de->subDays($dias), $de->subDay());
    }

    /** O periodo vizinho para frente (mesmas regras), ou null quando ja chega em hoje. */
    public function proximo(): ?self
    {
        if ($this->ate >= $this->hoje) {
            return null;
        }

        $de = CarbonImmutable::parse($this->de);
        $ate = CarbonImmutable::parse($this->ate);

        if ($this->ehSemana()) {
            return $this->cortado($de->addWeek(), $de->addWeek()->addDays(6));
        }

        if ($this->ehMes()) {
            $mes = $de->addMonth();

            return $this->cortado($mes, $mes->endOfMonth());
        }

        return $this->cortado($ate->addDay(), $ate->addDays($this->dias()));
    }

    /** Titulo curto: "Hoje · sabado", "Esta semana", "Mes", "Periodo". */
    public function rotulo(): string
    {
        if ($this->umDia()) {
            $dia = CarbonImmutable::parse($this->de)->locale('pt_BR')->isoFormat('dddd');
            $ontem = self::d(CarbonImmutable::parse($this->hoje)->subDay());

            return match ($this->de) {
                $this->hoje => "Hoje · {$dia}",
                $ontem => "Ontem · {$dia}",
                default => $dia,
            };
        }

        $atalho = $this->atalho();

        return match (true) {
            $atalho !== null => self::rotuloDoAtalho($atalho),
            $this->ehSemana(false) => 'Semana',
            $this->ehMes(false) => 'Mês',
            default => 'Período',
        };
    }

    /** As datas por extenso curto: "19/12/2026" ou "14/12 a 19/12/2026 · 6 dias". */
    public function datas(): string
    {
        $de = CarbonImmutable::parse($this->de);
        $ate = CarbonImmutable::parse($this->ate);

        if ($this->umDia()) {
            return $ate->format('d/m/Y');
        }

        $inicio = $de->year === $ate->year ? $de->format('d/m') : $de->format('d/m/Y');

        return "{$inicio} a {$ate->format('d/m/Y')} · {$this->dias()} dias";
    }

    /** @return array{de: string, ate: string} */
    public function parametros(): array
    {
        return ['de' => $this->de, 'ate' => $this->ate];
    }

    /**
     * Segunda a domingo inteiro — ou, com `$emCurso`, a semana de hoje ate hoje. Um dia so nunca
     * e "semana" (hoje numa segunda anda dia a dia).
     */
    private function ehSemana(bool $emCurso = true): bool
    {
        if ($this->umDia()) {
            return false;
        }

        $de = CarbonImmutable::parse($this->de);

        if (! $de->isMonday()) {
            return false;
        }

        return $this->ate === self::d($de->addDays(6))
            || ($emCurso && $this->de === self::d(CarbonImmutable::parse($this->hoje)->startOfWeek(CarbonInterface::MONDAY)) && $this->ate === $this->hoje);
    }

    /** Mes civil inteiro — ou, com `$emCurso`, do dia 1 de hoje ate hoje. Um dia so nunca e "mes". */
    private function ehMes(bool $emCurso = true): bool
    {
        if ($this->umDia()) {
            return false;
        }

        $de = CarbonImmutable::parse($this->de);

        if ($de->day !== 1) {
            return false;
        }

        return $this->ate === self::d($de->endOfMonth())
            || ($emCurso && $this->de === self::d(CarbonImmutable::parse($this->hoje)->startOfMonth()) && $this->ate === $this->hoje);
    }

    /** Novo periodo com `ate` cortado em hoje e `de` nunca depois de `ate`. */
    private function cortado(CarbonImmutable $de, CarbonImmutable $ate): self
    {
        $ate = min(self::d($ate), $this->hoje);

        return new self(min(self::d($de), $ate), $ate, $this->hoje);
    }

    private static function d(CarbonImmutable $data): string
    {
        return $data->toDateString();
    }
}
