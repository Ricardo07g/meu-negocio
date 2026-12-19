<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Actions;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Actions\ValidarPlanoAction;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;

class CriarUsuarioAction
{
    public function __construct(
        private ValidarPlanoAction $validarPlano,
    ) {}

    /** @param bool $cadastroDaRede o 1o Admin de uma rede que acabou de se cadastrar (RedeService) */
    public function executar(Rede $rede, UsuarioData $data, bool $cadastroDaRede = false): Usuario
    {
        $this->validarAssentos($rede, $data);

        $papel = $data->papel;
        // Resolvido antes de criar: perfil invalido nao deixa usuario orfao.
        $perfil = PerfilAcesso::atribuivelNaRede($rede->id, (string) $papel);

        $usuario = Usuario::create([
            'rede_id' => $rede->id,
            // A tela nao tem campo de empresa default — so os checkboxes do
            // pivot. Sem este fallback todo funcionario nascia com `empresa_id`
            // nulo e, no login, sem unidade para abrir.
            'empresa_id' => $data->empresa_id ?? $this->primeiraEmpresa($data),
            'nome' => $data->nome,
            'email' => $data->email,
            'password' => $data->password,
            'ativo' => true,
            'atende' => $data->atende ?? ($papel === PerfilAcesso::ADMIN),
        ]);

        // O model, nao o nome: por nome, o Spatie escolheria o perfil de qualquer rede.
        $usuario->assignRole($perfil);

        activity('alteracoes')
            ->performedOn($usuario)
            ->causedBy(auth()->user())
            ->withProperties(['perfil' => ['antes' => null, 'depois' => $perfil->name]]
                + ($cadastroDaRede ? ['origem' => DescricaoAtividade::ORIGEM_CADASTRO_DA_REDE] : []))
            ->log(DescricaoAtividade::AtribuiuPerfilAoUsuario->value);

        if ($data->empresas !== null) {
            // Pivot empresa_usuario tem rede_id obrigatorio.
            $sync = collect($data->empresas)
                ->mapWithKeys(fn ($id) => [(int) $id => ['rede_id' => $usuario->rede_id]])
                ->all();
            $usuario->empresas()->sync($sync);
        }

        return $usuario;
    }

    /** Empresa default = a primeira unidade a que o usuario recebeu acesso. */
    private function primeiraEmpresa(UsuarioData $data): ?int
    {
        $primeira = collect($data->empresas ?? [])->first();

        return $primeira !== null ? (int) $primeira : null;
    }

    /**
     * O limite de usuarios e da licenca de cada unidade, nao da rede: um usuario com
     * acesso a tres empresas ocupa um assento em cada uma.
     */
    private function validarAssentos(Rede $rede, UsuarioData $data): void
    {
        $ids = $data->empresas ?? array_filter([$data->empresa_id]);

        foreach ($rede->empresas()->whereIn('id', $ids)->get() as $empresa) {
            $this->validarPlano->executar($empresa, 'usuario');
        }
    }
}
