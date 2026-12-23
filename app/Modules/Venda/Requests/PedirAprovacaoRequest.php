<?php

declare(strict_types=1);

namespace App\Modules\Venda\Requests;

use App\Modules\Venda\Requests\Concerns\NormalizaMotivo;
use App\Modules\Venda\Services\AprovacoesDeDesconto;

/** O formulario de venda (mesmas regras de gravar) mais o motivo do desconto. */
class PedirAprovacaoRequest extends CriarVendaRequest
{
    use NormalizaMotivo;

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            // Cobrar um atendimento vai pelo preco do cadastro: nao ha desconto a aprovar.
            'agendamento_id' => ['prohibited'],
            'motivo' => ['required', 'string', 'max:'.AprovacoesDeDesconto::MOTIVO_MAX],
        ]);
    }

    public function messages(): array
    {
        return parent::messages() + [
            'agendamento_id.prohibited' => 'A cobrança de um atendimento não tem desconto.',
            'motivo.required' => 'Escreva o motivo do desconto.',
            'motivo.max' => 'O motivo pode ter até '.AprovacoesDeDesconto::MOTIVO_MAX.' caracteres.',
        ];
    }

    /**
     * O que a tela precisa para voltar preenchida: so o que a validacao conhece.
     *
     * @return array<string, mixed>
     */
    public function formularioDaVenda(): array
    {
        return $this->safe()->except(['motivo', 'aprovacao_id']);
    }
}
