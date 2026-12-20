<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Requests;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Traits\PreservaImagemRascunho;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\{Exists, Password};

class SalvarUsuarioRequest extends FormRequest
{
    use PreservaImagemRascunho;

    public function authorize(): bool
    {
        return $this->user()->can(
            $this->isMethod('post') ? 'usuario.criar' : 'usuario.editar'
        );
    }

    public function rules(): array
    {
        $criando = $this->isMethod('post');
        $usuarioId = $this->route('usuario');
        $ehAdmin = $this->input('papel') === PerfilAcesso::ADMIN;
        $redeId = $this->user()?->rede_id;

        return [
            'nome' => ['required', 'string', 'max:200'],
            'email' => [
                'required',
                'email',
                $criando
                    ? Rule::unique('usuarios', 'email')
                    : Rule::unique('usuarios', 'email')->ignore($usuarioId),
            ],
            'password' => [$criando ? 'required' : 'nullable', 'string', Password::defaults()],
            'empresa_id' => ['nullable', 'integer', $this->empresaDaRede($redeId)],
            'papel' => [$criando ? 'required' : 'nullable', 'string', $this->perfilDaRede($redeId)],
            'ativo' => ['nullable', 'boolean'],
            'atende' => ['nullable', 'boolean'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remover_foto' => ['nullable', 'boolean'],
            // Admin nao precisa de pivot (acessa tudo). Nao-admin: array obrigatorio com >= 1 empresa da propria rede.
            'empresas' => [$ehAdmin ? 'nullable' : 'required', 'array', $ehAdmin ? 'nullable' : 'min:1'],
            'empresas.*' => ['integer', $this->empresaDaRede($redeId)],
        ];
    }

    /** Empresa da rede do usuario logado. Sem rede, fecha: nenhuma empresa e aceita. */
    private function empresaDaRede(mixed $redeId): Exists
    {
        return Rule::exists('empresas', 'id')->where('rede_id', $redeId ?: 0);
    }

    /** O perfil escolhido e da rede do usuario logado ou o Admin de sistema (rede_id nulo). */
    private function perfilDaRede(mixed $redeId): Exists
    {
        return Rule::exists('roles', 'name')->where(fn ($q) => $q
            ->where('guard_name', 'web')
            ->where(fn ($visiveis) => $visiveis
                ->where('rede_id', $redeId ?: 0)
                ->orWhere(fn ($sistema) => $sistema->whereNull('rede_id')->where('name', PerfilAcesso::ADMIN))));
    }

    public function messages(): array
    {
        return [
            'empresas.required' => 'Selecione ao menos uma empresa para o usuario.',
            'empresas.min' => 'Selecione ao menos uma empresa para o usuario.',
            'papel.exists' => 'Perfil de acesso inválido.',
            'empresa_id.exists' => 'Empresa invalida ou fora da sua rede.',
            'empresas.*.exists' => 'Empresa invalida ou fora da sua rede.',
        ];
    }
}
