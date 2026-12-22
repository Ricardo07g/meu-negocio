<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use App\Modules\Seguranca\Configuracoes\{CatalogoDeSeguranca, ItemComModos};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `PATCH seguranca/configuracoes/{chave}/modo` (JSON). Mesma alcada e mesmo codigo (so os 6
 * digitos do app) de `AlterarConfiguracaoRequest`; a lista de modos valida o servico.
 */
class AlterarModoRequest extends FormRequest
{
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

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'modo' => ['required', 'string'],
            'codigo' => ['required', 'regex:/^\d{6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        // A recusa fala a lingua do item ("Escolha um dos periodos da lista." na troca de senha).
        $item = app(CatalogoDeSeguranca::class)->item((string) $this->route('chave'));
        $escolha = $item instanceof ItemComModos ? $item->recusaDoModoInvalido() : 'Escolha uma das opções.';

        return [
            'modo.required' => $escolha,
            'modo.string' => $escolha,
            'codigo.required' => AlterarConfiguracaoRequest::MSG_FORMATO,
            'codigo.regex' => AlterarConfiguracaoRequest::MSG_FORMATO,
        ];
    }
}
