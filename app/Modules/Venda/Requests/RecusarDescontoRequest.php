<?php

declare(strict_types=1);

namespace App\Modules\Venda\Requests;

use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Requests\Concerns\NormalizaMotivo;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use Illuminate\Foundation\Http\FormRequest;

/** O vendedor le o motivo na tela dele: por isso e obrigatorio. A alcada sobre o pedido e do controller. */
class RecusarDescontoRequest extends FormRequest
{
    use NormalizaMotivo;

    public function authorize(): bool
    {
        return $this->user()->can('viewAny', AprovacaoDeDesconto::class);
    }

    public function rules(): array
    {
        return ['motivo' => ['required', 'string', 'max:'.AprovacoesDeDesconto::MOTIVO_MAX]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'motivo.required' => 'Escreva o motivo da recusa.',
            'motivo.max' => 'O motivo pode ter até '.AprovacoesDeDesconto::MOTIVO_MAX.' caracteres.',
        ];
    }
}
