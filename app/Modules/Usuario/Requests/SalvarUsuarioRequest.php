<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Requests;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\PreservaImagemRascunho;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\{Exists, In, Password};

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
            'empresa_id' => ['nullable', 'integer', $this->empresaDaRede($redeId), ...$this->empresaAlcancada()],
            'papel' => [$criando ? 'required' : 'nullable', 'string', $this->perfilDaRede($redeId)],
            'ativo' => ['nullable', 'boolean'],
            'atende' => ['nullable', 'boolean'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remover_foto' => ['nullable', 'boolean'],
            // Admin nao precisa de pivot (acessa tudo). Nao-admin: array obrigatorio com >= 1 empresa da propria rede.
            'empresas' => [$ehAdmin ? 'nullable' : 'required', 'array', $ehAdmin ? 'nullable' : 'min:1'],
            'empresas.*' => ['integer', $this->empresaDaRede($redeId), ...$this->empresaAlcancada()],
        ];
    }

    /** Empresa da rede do usuario logado. Sem rede, fecha: nenhuma empresa e aceita. */
    private function empresaDaRede(mixed $redeId): Exists
    {
        return Rule::exists('empresas', 'id')->where('rede_id', $redeId ?: 0);
    }

    /**
     * Quem nao e Admin so da acesso a unidades que ele mesmo acessa (ADR-0040): a alcada sobre desconto
     * vale por unidade. As que a pessoa editada ja tem continuam validas.
     *
     * @return list<In>
     */
    private function empresaAlcancada(): array
    {
        $quem = $this->user();

        if (! $quem instanceof Usuario || $quem->hasRole(PerfilAcesso::ADMIN)) {
            return [];
        }

        $alvo = $this->route('usuario');
        $ids = $quem->unidadesAcessiveis()->pluck('id');

        if ($alvo instanceof Usuario) {
            $ids = $ids->merge($alvo->empresas()->pluck('empresas.id'))->push($alvo->empresa_id)->filter();
        }

        return [Rule::in($ids->unique()->all())];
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
            'empresa_id.in' => 'Você só dá acesso às unidades que você acessa.',
            'empresas.*.in' => 'Você só dá acesso às unidades que você acessa.',
        ];
    }
}
