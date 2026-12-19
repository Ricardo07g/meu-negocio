<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\Models\Atividade;

/**
 * Filtros do relatorio da auditoria (GET): o dia — o de Sao Paulo, nunca futuro —, os
 * filtros do recorte e o cursor da pagina.
 */
class FiltrarAuditoriaRequest extends RecorteAuditoriaRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Atividade::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'dia' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoje()],
            ...parent::rules(),
            'cursor' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'dia.date_format' => 'Informe o dia no formato AAAA-MM-DD.',
            'dia.before_or_equal' => 'Não há auditoria de um dia que ainda não chegou.',
            ...parent::messages(),
        ];
    }

    /** Dia consultado (`Y-m-d`, no fuso da auditoria): o informado ou hoje. */
    public function dia(): string
    {
        return $this->dataValidada('dia') ?? $this->hoje();
    }

    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
