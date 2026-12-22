<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use App\Modules\Seguranca\Enums\QuandoTrocarSenha;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST seguranca/configuracoes/troca-de-senha` (JSON): o Admin pede a troca de senha a toda a
 * equipe. Mesma alcada e mesmo codigo (so os 6 digitos do app) de `AlterarConfiguracaoRequest`.
 */
class PedirTrocaDeSenhaRequest extends FormRequest
{
    public const MSG_QUANDO = 'Escolha quando a troca começa: agora ou amanhã.';

    public function authorize(): bool
    {
        $usuario = $this->user();

        return $usuario instanceof Usuario
            && $usuario->rede !== null
            && $usuario->can('configurarSeguranca', $usuario->rede);
    }

    protected function prepareForValidation(): void
    {
        $codigo = $this->input('codigo');

        if (is_string($codigo)) {
            $this->merge(['codigo' => preg_replace('/[\s-]+/', '', $codigo) ?? $codigo]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'quando' => ['required', 'string', Rule::enum(QuandoTrocarSenha::class)],
            'codigo' => ['required', 'regex:/^\d{6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'quando.required' => self::MSG_QUANDO,
            'quando.string' => self::MSG_QUANDO,
            'quando.enum' => self::MSG_QUANDO,
            'codigo.required' => AlterarConfiguracaoRequest::MSG_FORMATO,
            'codigo.regex' => AlterarConfiguracaoRequest::MSG_FORMATO,
        ];
    }

    public function quando(): QuandoTrocarSenha
    {
        return QuandoTrocarSenha::from($this->string('quando')->toString());
    }
}
