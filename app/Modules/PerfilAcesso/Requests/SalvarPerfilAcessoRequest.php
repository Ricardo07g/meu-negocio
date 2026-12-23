<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Requests;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SalvarPerfilAcessoRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->isMethod('post')) {
            return $this->user()->can('papel.criar');
        }

        // Na edicao a policy decide ANTES da validacao: perfil de sistema e 403, nao erro de campo.
        return $this->user()->can('update', $this->route('perfil_acesso'));
    }

    public function rules(): array
    {
        $criando = $this->isMethod('post');
        $redeId = $this->user()->rede_id;
        $perfilId = $this->route('perfil_acesso')?->id ?? null;

        return [
            'name' => [
                // bail: nome que nao e texto (ex.: name[]=x) para no `string`, antes das regras abaixo.
                'bail',
                'required',
                'string',
                'max:50',
                // "admin" (qualquer grafia) e o perfil de sistema: nenhuma rede o cria nem o reaproveita.
                fn (string $atributo, mixed $valor, \Closure $falhar) => is_string($valor) && PerfilAcesso::nomeReservado($valor)
                    ? $falhar('O nome "Admin" é reservado ao perfil de sistema.')
                    : null,
                // Unico POR REDE: a validacao nunca enxerga (nem revela) perfis de outras redes.
                $criando
                    ? Rule::unique('roles', 'name')->where('rede_id', $redeId)
                    : Rule::unique('roles', 'name')->where('rede_id', $redeId)->ignore($perfilId),
            ],
            'permissoes' => ['nullable', 'array'],
            'permissoes.*' => ['string', 'exists:permissions,name'],
            // Quem pode MUDAR o limite e o controller que decide (so o Admin de sistema).
            'limite_desconto' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['limite_desconto' => 'limite de desconto'];
    }
}
