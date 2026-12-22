<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * `POST senha/trocar`: a troca obrigatoria (ou antecipada pelo aviso). Aqui so o formato — a senha
 * forte do sistema, a confirmacao e "diferente da atual". A senha atual e conferida no controller,
 * onde o erro soma no contador da conta (5 = bloqueio de 10 minutos).
 */
class TrocarSenhaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $atual = $this->input('senha_atual');

        return [
            'senha_atual' => ['required', 'string'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed', Rule::notIn([is_string($atual) ? $atual : ''])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'senha_atual.required' => 'Digite a senha atual.',
            'password.required' => 'Digite a senha nova.',
            'password.confirmed' => 'A confirmação da senha nova não confere.',
            'password.not_in' => 'A senha nova precisa ser diferente da atual.',
        ];
    }
}
