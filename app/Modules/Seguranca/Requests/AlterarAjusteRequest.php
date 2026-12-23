<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Requests;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `PATCH seguranca/configuracoes/{chave}/ajustes/{ajuste}` (JSON, ADR-0038). Mesma alcada e mesmo
 * codigo (so os 6 digitos do app) de `AlterarConfiguracaoRequest`. O `valor` e texto (opcoes) ou
 * lista (caixas) e quem o valida e o item: as recusas falam a lingua dele.
 */
class AlterarAjusteRequest extends FormRequest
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

        // Nenhuma caixa marcada chega sem o campo (ou nulo): vira lista vazia, e o item recusa.
        if (! $this->has('valor') || $this->input('valor') === null) {
            $this->merge(['valor' => []]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'valor' => ['present'],
            'codigo' => ['required', 'regex:/^\d{6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'codigo.required' => AlterarConfiguracaoRequest::MSG_FORMATO,
            'codigo.regex' => AlterarConfiguracaoRequest::MSG_FORMATO,
        ];
    }

    /** @return string|list<string> */
    public function valor(): string|array
    {
        $valor = $this->input('valor');

        if (is_array($valor)) {
            return array_values(array_map(fn ($v): string => is_scalar($v) ? (string) $v : '', $valor));
        }

        return is_scalar($valor) ? (string) $valor : '';
    }
}
