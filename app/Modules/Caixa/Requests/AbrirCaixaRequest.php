<?php

declare(strict_types=1);

namespace App\Modules\Caixa\Requests;

use App\Support\Relogio;
use Illuminate\Foundation\Http\FormRequest;

class AbrirCaixaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('financeiro.criar');
    }

    public function rules(): array
    {
        return [
            'saldo_abertura' => ['required', 'numeric', 'min:0'],
            // "Hoje" e o dia local: em UTC, as 22h de Brasilia ja seria amanha.
            'data' => ['required', 'date', 'before_or_equal:'.Relogio::hoje()],
            'observacao' => ['nullable', 'string'],
        ];
    }
}
