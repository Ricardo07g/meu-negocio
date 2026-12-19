<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Exceptions\NegocioException;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Actions\CriarUsuarioAction;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Services\UsuarioService;
use Database\Factories\UsuarioFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * O usuario so recebe perfil da propria rede (ou o Admin de sistema): a tela lista so esses,
 * a validacao recusa os demais e a atribuicao resolve o perfil pela rede, nao so pelo nome.
 */
class PerfilDoUsuarioPorRedeTest extends TestCase
{
    use RefreshDatabase;

    private const EXCLUSIVO_A = 'Perfil Exclusivo da Rede A';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->criarRede('a');
        $this->b = $this->criarRede('b');
    }

    /** @param list<string> $permissoes */
    private function perfil(Rede $rede, string $nome, array $permissoes = []): PerfilAcesso
    {
        $perfil = PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)
            ->create(['name' => $nome, 'guard_name' => 'web', 'rede_id' => $rede->id]);
        $perfil->syncPermissions($permissoes);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $perfil;
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $ctx */
    private function logarComo(array $ctx): void
    {
        $this->actingAs($ctx['usuario']);
        session(['empresas_atuais' => [$ctx['empresa']->id]]);
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $ctx */
    private function payload(array $ctx, string $papel, array $extra = []): array
    {
        return $extra + [
            'nome' => 'Funcionario Novo',
            'email' => 'novo'.random_int(1, 999_999).'@teste.com',
            'password' => 'senha-forte-123',
            'papel' => $papel,
            'empresas' => [$ctx['empresa']->id],
        ];
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $ctx */
    private function funcionario(array $ctx, PerfilAcesso $perfil): Usuario
    {
        $usuario = UsuarioFactory::new()->create([
            'rede_id' => $ctx['rede']->id,
            'empresa_id' => $ctx['empresa']->id,
        ]);
        $usuario->assignRole($perfil);
        $usuario->empresas()->sync([$ctx['empresa']->id => ['rede_id' => $ctx['rede']->id]]);

        return $usuario;
    }

    public function test_form_de_criar_da_rede_b_nao_lista_perfil_exclusivo_da_rede_a(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $this->perfil($this->b['rede'], 'Perfil da Rede B');
        $this->logarComo($this->b);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertDontSee(self::EXCLUSIVO_A)
            ->assertSee('Perfil da Rede B')
            ->assertSee('Admin');
    }

    public function test_form_de_editar_da_rede_b_nao_lista_perfil_exclusivo_da_rede_a(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $perfilB = $this->perfil($this->b['rede'], 'Perfil da Rede B');
        $funcionario = $this->funcionario($this->b, $perfilB);
        $this->logarComo($this->b);

        $this->get(route('usuarios.edit', $funcionario))
            ->assertOk()
            ->assertDontSee(self::EXCLUSIVO_A);
    }

    public function test_criar_usuario_com_perfil_que_so_existe_em_outra_rede_e_422(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $this->logarComo($this->b);
        $antes = Usuario::withoutGlobalScopes()->count();

        $this->from(route('usuarios.create'))
            ->post(route('usuarios.store'), $this->payload($this->b, self::EXCLUSIVO_A))
            ->assertSessionHasErrors('papel');

        $this->assertSame($antes, Usuario::withoutGlobalScopes()->count());
    }

    public function test_editar_usuario_para_perfil_de_outra_rede_e_422_e_nao_muda(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $perfilB = $this->perfil($this->b['rede'], 'Perfil da Rede B');
        $funcionario = $this->funcionario($this->b, $perfilB);
        $this->logarComo($this->b);

        $this->from(route('usuarios.edit', $funcionario))
            ->put(route('usuarios.update', $funcionario), $this->payload($this->b, self::EXCLUSIVO_A, ['email' => $funcionario->email]))
            ->assertSessionHasErrors('papel');

        $perfis = $funcionario->fresh()->roles()->withoutGlobalScopes()->get();
        $this->assertSame(['Perfil da Rede B'], $perfis->pluck('name')->all());
        $this->assertSame($this->b['rede']->id, $perfis->first()->rede_id);
    }

    public function test_perfis_de_mesmo_nome_em_redes_diferentes_atribuem_o_da_propria_rede(): void
    {
        $perfilA = $this->perfil($this->a['rede'], 'Recepcao', ['cliente.ver']);
        $perfilB = $this->perfil($this->b['rede'], 'Recepcao', ['produto.ver']);
        $this->logarComo($this->b);
        $payload = $this->payload($this->b, 'Recepcao');

        $this->post(route('usuarios.store'), $payload)->assertRedirect(route('usuarios.index'));

        $criado = Usuario::withoutGlobalScopes()->where('email', $payload['email'])->firstOrFail();
        $perfil = $criado->roles()->withoutGlobalScopes()->firstOrFail();

        $this->assertSame($perfilB->id, $perfil->id);
        $this->assertNotSame($perfilA->id, $perfil->id);
        $this->assertSame($this->b['rede']->id, $perfil->rede_id);
        $this->assertTrue($criado->can('produto.ver'));
        $this->assertFalse($criado->can('cliente.ver'));
    }

    public function test_editar_com_perfis_de_mesmo_nome_atribui_o_da_propria_rede(): void
    {
        $this->perfil($this->a['rede'], 'Recepcao', ['cliente.ver']);
        $perfilB = $this->perfil($this->b['rede'], 'Recepcao', ['produto.ver']);
        $outroB = $this->perfil($this->b['rede'], 'Financeiro');
        $funcionario = $this->funcionario($this->b, $outroB);
        $this->logarComo($this->b);

        $this->put(route('usuarios.update', $funcionario), $this->payload($this->b, 'Recepcao', ['email' => $funcionario->email]))
            ->assertRedirect(route('usuarios.index'));

        $perfil = $funcionario->fresh()->roles()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($perfilB->id, $perfil->id);
    }

    public function test_admin_de_sistema_e_atribuivel_em_qualquer_rede(): void
    {
        $this->logarComo($this->b);
        $payload = $this->payload($this->b, 'Admin');

        $this->post(route('usuarios.store'), $payload)->assertRedirect(route('usuarios.index'));

        $criado = Usuario::withoutGlobalScopes()->where('email', $payload['email'])->firstOrFail();
        $this->assertTrue($criado->hasRole('Admin'));
        $this->assertNull($criado->roles()->withoutGlobalScopes()->firstOrFail()->rede_id);
    }

    public function test_registro_de_nova_rede_da_ao_primeiro_usuario_o_admin_de_sistema(): void
    {
        // Ja existem redes com perfis proprios: o registro (deslogado) nao pode pegar nenhum deles.
        $this->perfil($this->a['rede'], 'Recepcao');

        $this->post('/registrar', [
            'nome' => 'Maria Empreendedora',
            'email' => 'maria@meunegocio.test',
            'password' => 'senha-forte-123',
            'password_confirmation' => 'senha-forte-123',
            'empresa' => 'Estudio Maria',
        ]);

        $usuario = Usuario::withoutGlobalScopes()->where('email', 'maria@meunegocio.test')->firstOrFail();
        $perfis = $usuario->roles()->withoutGlobalScopes()->get();

        $this->assertCount(1, $perfis);
        $this->assertSame('Admin', $perfis->first()->name);
        $this->assertNull($perfis->first()->rede_id);
        $this->assertTrue($usuario->hasRole('Admin'));
    }

    public function test_atendentes_da_empresa_nao_inclui_perfil_de_rede_chamado_parecido_com_admin(): void
    {
        $perfil = $this->perfil($this->a['rede'], 'Admin Financeiro');
        $outraEmpresa = Empresa::create([
            'rede_id' => $this->a['rede']->id,
            'plano_id' => $this->a['empresa']->plano_id,
            'nome' => 'Outra Unidade',
        ]);
        $parecido = $this->funcionario($this->a, $perfil);
        $parecido->empresas()->sync([$outraEmpresa->id => ['rede_id' => $this->a['rede']->id]]);
        $parecido->update(['atende' => true]);

        $ids = Usuario::withoutGlobalScopes()->atendentesDaEmpresa($this->a['empresa']->id)->pluck('id');

        $this->assertTrue($ids->contains($this->a['usuario']->id), 'O Admin de sistema atende em toda a rede.');
        $this->assertFalse($ids->contains($parecido->id));
    }

    // ── Defesa em profundidade na camada de dominio (sem passar pela validacao) ──

    public function test_action_recusa_perfil_de_outra_rede(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $antes = Usuario::withoutGlobalScopes()->count();

        try {
            app(CriarUsuarioAction::class)->executar($this->b['rede'], new UsuarioData(
                nome: 'Intruso',
                email: 'intruso@teste.com',
                password: 'senha-forte-123',
                empresa_id: $this->b['empresa']->id,
                papel: self::EXCLUSIVO_A,
            ));
            $this->fail('Perfil de outra rede deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertSame('Perfil de acesso inválido para esta rede.', $e->getMessage());
        }

        $this->assertSame($antes, Usuario::withoutGlobalScopes()->count(), 'Nenhum usuario pode ficar criado sem perfil.');
    }

    public function test_service_recusa_trocar_para_perfil_de_outra_rede(): void
    {
        $this->perfil($this->a['rede'], self::EXCLUSIVO_A);
        $perfilB = $this->perfil($this->b['rede'], 'Perfil da Rede B');
        $funcionario = $this->funcionario($this->b, $perfilB);

        try {
            app(UsuarioService::class)->atualizar($funcionario, new UsuarioData(
                nome: $funcionario->nome,
                email: $funcionario->email,
                papel: self::EXCLUSIVO_A,
            ));
            $this->fail('Perfil de outra rede deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertSame('Perfil de acesso inválido para esta rede.', $e->getMessage());
        }

        $this->assertSame(['Perfil da Rede B'], $funcionario->fresh()->roles()->withoutGlobalScopes()->pluck('name')->all());
    }
}
