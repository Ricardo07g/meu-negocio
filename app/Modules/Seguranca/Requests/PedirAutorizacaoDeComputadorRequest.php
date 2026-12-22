<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** Pedido de autorizacao do computador: so o nome opcional ("Recepção"); a pessoa e o navegador vem da sessao e do cookie. */
class PedirAutorizacaoDeComputadorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'nome' => ['nullable', 'string', 'max:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nome.max' => 'Use até 40 caracteres para o nome do computador.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nome'))) {
            $this->merge(['nome' => Str::squish($this->input('nome'))]);
        }
    }

    public function nome(): ?string
    {
        $nome = $this->validated('nome');

        return is_string($nome) && $nome !== '' ? $nome : null;
    }
}
