<?php

declare(strict_types=1);

namespace App\Modules\Venda\DTOs;

use Carbon\Carbon;
use Spatie\LaravelData\Data;

class VenderEtapasData extends Data
{
    public function __construct(
        public int $cliente_id,
        public int $servico_id,
        public int $atendente_id,
        public float $valor_total,
        public string $horario,
        /** @var array<string> Array de datas no formato Y-m-d */
        public array $datas,
        /** @var array<string>|null Array de horários no formato H:i (um por sessão) */
        public ?array $horarios = null,
    ) {}

    /**
     * O inicio de cada sessao: o horario proprio dela ou, sem ele, o da venda. E a unica conta — a
     * agenda grava exatamente o que quem aprovou o desconto leu (ADR-0040).
     *
     * @return list<Carbon>
     */
    public function sessoes(): array
    {
        $sessoes = [];

        foreach ($this->datas as $i => $data) {
            $sessoes[] = Carbon::parse($data.' '.($this->horarios[$i] ?? $this->horario));
        }

        return $sessoes;
    }
}
