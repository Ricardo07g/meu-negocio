<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use App\Modules\Seguranca\Services\ConfiguracoesDeSeguranca;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `PATCH seguranca/configuracoes/{chave}` (JSON). A alcada e a da RedePolicy com a rede de quem
 * esta logado — a rede nunca vem da requisicao. O codigo e so o do app (6 digitos): senha e
 * codigo de recuperacao caem no formato e nem chegam a ser conferidos.
 *
 * @see ConfiguracoesDeSeguranca::alterar()
 */
class AlterarConfiguracaoRequest extends FormRequest
{
    public const MSG_FORMATO = 'Digite os 6 números do aplicativo.';

    public function authorize(): bool
    {
        $usuario = $this->user();

        return $usuario instanceof Usuario
            && $usuario->rede !== null
            && $usuario->can('configurarSeguranca', $usuario->rede);
    }

    /** Colado do app com espaco ou hifen ("123 456", "123-456"): o servidor normaliza. */
    protected function prepareForValidation(): void
    {
        $codigo = $this->input('codigo');

        if (is_string($codigo)) {
            $this->merge(['codigo' => preg_replace('/[\s-]+/', '', $codigo) ?? $codigo]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'ativa' => ['required', 'boolean'],
            'codigo' => ['required', 'regex:/^\d{6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'ativa.required' => 'Informe se a configuração fica ativa ou inativa.',
            'ativa.boolean' => 'Informe se a configuração fica ativa ou inativa.',
            'codigo.required' => self::MSG_FORMATO,
            'codigo.regex' => self::MSG_FORMATO,
        ];
    }
}
