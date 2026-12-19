<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmarIdentidadeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'valor' => ['required', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'valor.required' => 'Informe o código ou a senha.',
            'valor.max' => 'Código ou senha inválidos.',
        ];
    }
}
