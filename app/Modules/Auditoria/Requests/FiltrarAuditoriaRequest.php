<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Support\PeriodoAuditoria;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * Filtros do relatorio da auditoria (GET): o periodo (`de`/`ate`, de 1 a `tela_max_dias` dias do
 * fuso de Sao Paulo, nunca futuro; `dia` segue aceito como periodo de um dia), os filtros do
 * recorte e o cursor da pagina.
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
            'de' => ['nullable', 'required_with:ate', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoje()],
            'ate' => ['nullable', 'required_with:de', 'date_format:Y-m-d', 'after_or_equal:de', 'before_or_equal:'.$this->hoje()],
            'dia' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoje()],
            ...parent::rules(),
            'cursor' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'de.required_with' => 'Informe o início do período.',
            'de.date_format' => 'Informe o início do período no formato AAAA-MM-DD.',
            'de.before_or_equal' => 'O período não pode começar num dia que ainda não chegou.',
            'ate.required_with' => 'Informe o fim do período.',
            'ate.date_format' => 'Informe o fim do período no formato AAAA-MM-DD.',
            'ate.after_or_equal' => 'O fim do período deve ser igual ou posterior ao início.',
            'ate.before_or_equal' => 'Não há auditoria de um dia que ainda não chegou.',
            'dia.date_format' => 'Informe o dia no formato AAAA-MM-DD.',
            'dia.before_or_equal' => 'Não há auditoria de um dia que ainda não chegou.',
            ...parent::messages(),
        ];
    }

    /** O teto do periodo na tela, so quando as duas datas ja passaram nas regras. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['de', 'ate']) || ! $this->filled(['de', 'ate'])) {
                return;
            }

            $maximo = (int) config('auditoria.tela_max_dias');
            $dias = (int) CarbonImmutable::parse((string) $this->input('de'))
                ->diffInDays(CarbonImmutable::parse((string) $this->input('ate'))) + 1;

            if ($dias > $maximo) {
                $validator->errors()->add('ate', "Na tela cabem até {$maximo} dias; para um período maior, use Exportar.");
            }
        }];
    }

    /**
     * Periodo consultado: `de`/`ate` quando informados (vencem), senao o `dia` legado como
     * periodo de um dia, senao hoje.
     */
    public function periodo(): PeriodoAuditoria
    {
        $de = $this->dataValidada('de');
        $ate = $this->dataValidada('ate');

        if ($de !== null && $ate !== null) {
            return new PeriodoAuditoria($de, $ate, $this->hoje());
        }

        $dia = $this->dataValidada('dia') ?? $this->hoje();

        return new PeriodoAuditoria($dia, $dia, $this->hoje());
    }

    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
