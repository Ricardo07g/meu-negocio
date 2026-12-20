<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Actions\CriarUsuarioAction;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class UsuarioService
{
    public function __construct(
        private CriarUsuarioAction $criarUsuario,
        private AvisosDeSeguranca $avisos,
    ) {}

    public function listar(int $perPage = 20): LengthAwarePaginator
    {
        return Usuario::with('arquivoPrincipal')->orderBy('nome')->paginate($perPage);
    }

    /**
     * Base da recomendacao de 2FA: usuarios ativos e nao suspensos da rede e quantos deles
     * ainda nao tem o 2FA ativo (segredo ou confirmacao ausentes).
     *
     * @return array{sem: int, total: int}
     */
    public function resumoDoisFatores(): array
    {
        $base = Usuario::where('ativo', true)->whereNull('suspenso_em');

        return [
            'sem' => (clone $base)->where(fn ($q) => $q->whereNull('two_factor_secret')->orWhereNull('two_factor_confirmed_at'))->count(),
            'total' => $base->count(),
        ];
    }

    public function buscar(int $id): Usuario
    {
        return Usuario::findOrFail($id);
    }

    /**
     * Usuario criado pelo Admin tambem confirma o e-mail (ADR-0022). O envio fica
     * aqui, e nao na Action, porque a Action tambem serve o registro e os seeders.
     */
    public function criar(Rede $rede, UsuarioData $data): Usuario
    {
        $usuario = $this->criarUsuario->executar($rede, $data);
        $usuario->enviarVerificacaoSemFalhar();

        // So quem esta logado cria usuario por aqui; o registro publico nao passa por este metodo.
        if (($ator = auth()->user()) instanceof Usuario) {
            $this->avisos->avisarAdminsDaRede((int) $rede->getKey(), TipoAviso::UsuarioCriado, [
                'usuario' => (string) $usuario->nome,
                'link' => route('usuarios.edit', $usuario),
            ], excetoUsuarioId: (int) $ator->getKey());
        }

        return $usuario;
    }

    public function atualizar(Usuario $usuario, UsuarioData $data): Usuario
    {
        // Antes de qualquer escrita: perfil invalido nao deixa a edicao pela metade.
        $perfil = $data->papel ? PerfilAcesso::atribuivelNaRede((int) $usuario->rede_id, $data->papel) : null;

        $emailAntes = $usuario->email;

        $campos = [
            'nome' => $data->nome,
            'email' => $data->email,
        ];

        if ($data->password) {
            $campos['password'] = $data->password;
        }

        if ($data->empresa_id !== null) {
            $campos['empresa_id'] = $data->empresa_id;
        }

        if ($data->ativo !== null) {
            $campos['ativo'] = $data->ativo;
        }

        if ($data->atende !== null) {
            $campos['atende'] = $data->atende;
        }

        $usuario->update($campos);
        $emailMudou = $usuario->wasChanged('email');
        $usuario->revalidarEmailSeAlterado();

        if ($data->password) {
            $quem = auth()->user();
            RegistroDeAcessos::senhaAlterada($usuario, $quem instanceof Usuario ? $quem : null);
            $this->avisos->avisarUsuario($usuario, TipoAviso::SenhaAlterada);
        }

        if ($emailMudou) {
            $this->avisos->avisarUsuario($usuario, TipoAviso::EmailAlterado, emailExtra: $emailAntes);
        }

        if ($perfil !== null) {
            $perfilAntes = $this->nomeDoPerfil($usuario);
            $usuario->syncRoles([$perfil]);

            if ($perfilAntes !== $perfil->name) {
                activity('alteracoes')
                    ->performedOn($usuario)
                    ->causedBy(auth()->user())
                    ->withProperties(['perfil' => ['antes' => $perfilAntes, 'depois' => $perfil->name]])
                    ->log(DescricaoAtividade::AlterouPerfilDoUsuario->value);

                $this->avisos->avisarAdminsDaRede((int) $usuario->rede_id, TipoAviso::PermissaoAlterada, [
                    'usuario' => (string) $usuario->nome,
                    'link' => route('usuarios.edit', $usuario),
                ], excetoUsuarioId: auth()->id() ? (int) auth()->id() : null);
            }
        }

        if ($data->empresas !== null) {
            // Pivot empresa_usuario tem rede_id obrigatorio.
            $sync = collect($data->empresas)
                ->mapWithKeys(fn ($id) => [(int) $id => ['rede_id' => $usuario->rede_id]])
                ->all();
            $usuario->empresas()->sync($sync);

            // Usuario sem empresa default (criado pela tela, que nao tem o campo)
            // ganha a primeira unidade a que tem acesso — senao fica sem unidade
            // para abrir no login.
            if ($usuario->empresa_id === null && ($primeira = collect($data->empresas)->first()) !== null) {
                $usuario->update(['empresa_id' => (int) $primeira]);
            }
        }

        return $usuario->fresh();
    }

    private function nomeDoPerfil(Usuario $usuario): ?string
    {
        return $usuario->roles()->value('name');
    }

    public function excluir(Usuario $usuario): void
    {
        $usuario->delete();
    }
}
