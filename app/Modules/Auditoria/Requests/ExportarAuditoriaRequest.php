<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Enums\FormatoExportacao;
use App\Modules\Auditoria\Models\Atividade;
use Carbon\CarbonImmutable;
use Illuminate\Validation\{Rule, Validator};

/**
 * Planilha (CSV/XLSX) de um periodo da auditoria, com os filtros da tela. O periodo e de dias
 * inteiros do fuso da auditoria: termina no maximo hoje e cobre no maximo
 * `auditoria.exportacao_max_dias` dias, contando o primeiro e o ultimo.
 */
class ExportarAuditoriaRequest extends RecorteAuditoriaRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('exportar', Atividade::class) ?? false;
    }

    public function rules(): array
    {
        $hoje = $this->hoje();

        return [
            'de' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$hoje],
            'ate' => ['required', 'date_format:Y-m-d', 'after_or_equal:de', 'before_or_equal:'.$hoje],
            'formato' => ['required', Rule::enum(FormatoExportacao::class)],
            ...parent::rules(),
        ];
    }

    public function messages(): array
    {
        return [
            'de.required' => 'Informe o início do período.',
            'de.date_format' => 'Informe o início do período no formato AAAA-MM-DD.',
            'de.before_or_equal' => 'O período não pode começar num dia que ainda não chegou.',
            'ate.required' => 'Informe o fim do período.',
            'ate.date_format' => 'Informe o fim do período no formato AAAA-MM-DD.',
            'ate.after_or_equal' => 'O fim do período deve ser igual ou posterior ao início.',
            'ate.before_or_equal' => 'Não há auditoria de um dia que ainda não chegou.',
            'formato.required' => 'Escolha o formato do arquivo.',
            'formato.enum' => 'Formato inválido.',
            ...parent::messages(),
        ];
    }

    /** O teto do periodo, so quando as duas datas ja passaram nas regras. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['de', 'ate'])) {
                return;
            }

            $maximo = (int) config('auditoria.exportacao_max_dias');
            $dias = (int) CarbonImmutable::parse((string) $this->input('de'))
                ->diffInDays(CarbonImmutable::parse((string) $this->input('ate'))) + 1;

            if ($dias > $maximo) {
                $validator->errors()->add('ate', "Exporte no máximo {$maximo} dias por arquivo; escolha um período menor.");
            }
        }];
    }

    /** Primeiro dia do periodo (`Y-m-d`, no fuso da auditoria). */
    public function de(): string
    {
        return (string) $this->dataValidada('de');
    }

    /** Ultimo dia do periodo, inclusive. */
    public function ate(): string
    {
        return (string) $this->dataValidada('ate');
    }

    public function formato(): FormatoExportacao
    {
        return FormatoExportacao::from((string) $this->validated('formato'));
    }
}
