<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use App\Support\{CamposForaDaTrilha, Percentual};
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Valor cru da trilha -> texto para o dono: "R$ 1.234,56", "18/11/2026 14:30" (instante, no
 * fuso da auditoria), "18/11/2026" (data), "Sim"/"Não", o rotulo do enum e o nome do registro
 * citado (ou "#id" quando nao e da rede). Vazio vira null. Dado pessoal
 * (CamposForaDaTrilha::MASCARAR) vira "valor oculto" — inclusive numa linha antiga que o
 * guardou antes da mascara.
 */
final class Formatador
{
    public const VALOR_OCULTO = 'valor oculto';

    /** @var array<class-string<Model>, array<string, mixed>> */
    private array $casts = [];

    public function __construct(
        private readonly Referencias $referencias,
        private readonly string $fuso,
    ) {}

    public static function dinheiro(mixed $valor): string
    {
        return 'R$ '.number_format((float) $valor, 2, ',', '.');
    }

    public function formatar(Descritor $descritor, string $campo, mixed $valor): ?string
    {
        if ($valor === null || $valor === '' || $valor === []) {
            return null;
        }

        if (self::mascarado($campo)) {
            return self::VALOR_OCULTO;
        }

        $traducao = $descritor->traducoes()[$campo] ?? null;
        if ($traducao !== null && is_scalar($valor) && isset($traducao[$valor])) {
            return $traducao[$valor];
        }

        $referencia = $descritor->referencias()[$campo] ?? null;
        if ($referencia !== null && is_numeric($valor)) {
            return $this->referencias->nome($referencia, (int) $valor) ?? '#'.(int) $valor;
        }

        if (in_array($campo, $descritor->dinheiro(), true)) {
            return self::dinheiro($valor);
        }

        if (in_array($campo, $descritor->percentuais(), true)) {
            return number_format((float) $valor, 2, ',', '.').'%';
        }

        if (in_array($campo, $descritor->percentuaisCurtos(), true) && is_numeric($valor)) {
            return Percentual::texto((float) $valor);
        }

        if (in_array($campo, $descritor->horariosMarcados(), true)) {
            return $this->data($valor)?->format('d/m/Y H:i');
        }

        return $this->pelaConversao($this->cast($descritor->modelo(), $campo), $valor);
    }

    /** Rotulo do campo sem o artigo ("Preço"), ou a coluna humanizada ("Qtd etapas"). */
    public function rotulo(Descritor $descritor, string $campo): string
    {
        $rotulo = $descritor->campos()[$campo] ?? null;

        if ($rotulo !== null) {
            return Str::ucfirst(self::semArtigo($rotulo));
        }

        return Str::ucfirst(str_replace('_', ' ', (string) preg_replace('/_id$/', '', $campo)));
    }

    /** Campo de dado pessoal: o relatorio diz que mudou, nunca o valor. */
    public static function mascarado(string $campo): bool
    {
        return in_array($campo, CamposForaDaTrilha::MASCARAR, true);
    }

    public static function semArtigo(string $texto): string
    {
        return (string) preg_replace('/^(o|a|os|as) /u', '', $texto);
    }

    private function pelaConversao(mixed $cast, mixed $valor): ?string
    {
        if (is_string($cast) && enum_exists($cast) && is_subclass_of($cast, \BackedEnum::class)) {
            try {
                $caso = is_int($valor) || is_string($valor) ? $cast::tryFrom($valor) : null;
            } catch (\TypeError) {
                $caso = null; // valor antigo de outro tipo (enum que mudou de string para int)
            }

            return match (true) {
                $caso === null => (string) $valor,
                method_exists($caso, 'label') => $caso->label(),
                default => Str::ucfirst(str_replace('_', ' ', (string) $caso->value)),
            };
        }

        if (is_bool($valor) || in_array($cast, ['boolean', 'bool'], true)) {
            return filter_var($valor, FILTER_VALIDATE_BOOL) ? 'Sim' : 'Não';
        }

        if (in_array($cast, ['date', 'immutable_date'], true)) {
            // Data sem hora nao e um instante: o dia gravado e o dia (nada de fuso).
            return $this->data($valor)?->format('d/m/Y');
        }

        if (is_string($cast) && (Str::startsWith($cast, ['datetime', 'immutable_datetime', 'timestamp']))) {
            return $this->data($valor)?->setTimezone($this->fuso)->format('d/m/Y H:i');
        }

        if (is_array($valor)) {
            return implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : (string) json_encode($item), $valor));
        }

        return is_scalar($valor) ? (string) $valor : (string) json_encode($valor);
    }

    /** O app grava em UTC; texto sem fuso e lido como UTC. */
    private function data(mixed $valor): ?CarbonImmutable
    {
        try {
            return is_string($valor) || $valor instanceof \DateTimeInterface
                ? CarbonImmutable::parse($valor, 'UTC')
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param class-string<Model> $classe */
    private function cast(string $classe, string $campo): mixed
    {
        if (! isset($this->casts[$classe])) {
            $this->casts[$classe] = is_subclass_of($classe, Model::class) ? (new $classe)->getCasts() : [];
        }

        return $this->casts[$classe][$campo] ?? null;
    }
}
