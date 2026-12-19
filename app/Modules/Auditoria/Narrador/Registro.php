<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

/**
 * O registro afetado por uma atividade, como o descritor o enxerga: o estado da linha no
 * banco (buscado em lote), por cima o que a trilha guardou (o antes, na exclusao; o depois,
 * na criacao e na alteracao) — a frase fala do registro como ele ficou naquela acao.
 */
final class Registro
{
    /** @param array<string, mixed> $atributos */
    public function __construct(
        public readonly ?int $id,
        private readonly array $atributos,
        private readonly Descritor $descritor,
        private readonly Formatador $formatador,
    ) {}

    public function valor(string $campo): mixed
    {
        return $this->atributos[$campo] ?? null;
    }

    /** O campo pronto para ler (dinheiro, data, rotulo do enum, nome do registro citado). */
    public function texto(string $campo): ?string
    {
        return $this->formatador->formatar($this->descritor, $campo, $this->valor($campo));
    }

    /** "#123" (ou "#?" sem registro afetado). */
    public function numero(): string
    {
        return '#'.($this->id ?? '?');
    }

    /** "o produto 'Corte'": a entidade e a identificacao, como a frase cita o registro. */
    public function alvo(): string
    {
        return $this->descritor->entidade().' '.$this->descritor->identificacao($this);
    }
}
