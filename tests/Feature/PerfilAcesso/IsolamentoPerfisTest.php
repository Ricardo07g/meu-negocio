<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Os perfis de acesso pertencem a uma rede: cada rede enxerga e altera so os proprios,
 * e o Admin de sistema nunca e editavel nem excluivel.
 */
class IsolamentoPerfisTest extends TestCase
{
    use RefreshDatabase;

    private const NOME_A = 'Perfil Exclusivo da Rede A';

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $b;

    private PerfilAcesso $perfilA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->criarRede('a');
        $this->b = $this->criarRede('b');

        $this->perfilA = PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->create([
            'name' => self::NOME_A,
            'guard_name' => 'web',
            'rede_id' => $this->a['rede']->id,
        ]);
        $this->perfilA->syncPermissions(['cliente.ver', 'cliente.criar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function logarComoB(): void
    {
        $this->actingAs($this->b['usuario']);
        session(['empresas_atuais' => [$this->b['empresa']->id]]);
    }

    private function perfilAIntacto(): void
    {
        $perfil = PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->findOrFail($this->perfilA->id);

        $this->assertSame(self::NOME_A, $perfil->name);
        $this->assertSame($this->a['rede']->id, $perfil->rede_id);
        $this->assertEqualsCanonicalizing(['cliente.ver', 'cliente.criar'], $perfil->permissions->pluck('name')->all());
    }

    public function test_index_nao_mostra_perfil_de_outra_rede(): void
    {
        $this->logarComoB();

        $this->get(route('perfis-acesso.index'))
            ->assertOk()
            ->assertDontSee(self::NOME_A);
    }

    public function test_show_de_perfil_de_outra_rede_e_404(): void
    {
        $this->logarComoB();

        $this->get(route('perfis-acesso.show', $this->perfilA->id))->assertNotFound();
    }

    public function test_edit_de_perfil_de_outra_rede_e_404(): void
    {
        $this->logarComoB();

        $this->get(route('perfis-acesso.edit', $this->perfilA->id))->assertNotFound();
    }

    public function test_update_de_perfil_de_outra_rede_e_404_e_nao_altera(): void
    {
        $this->logarComoB();

        $this->put(route('perfis-acesso.update', $this->perfilA->id), [
            'name' => 'Invadido',
            'permissoes' => ['produto.ver'],
        ])->assertNotFound();

        $this->perfilAIntacto();
    }

    public function test_destroy_de_perfil_de_outra_rede_e_404_e_nao_exclui(): void
    {
        $this->logarComoB();

        $this->delete(route('perfis-acesso.destroy', $this->perfilA->id))->assertNotFound();

        $this->perfilAIntacto();
    }

    public function test_outra_rede_cria_perfil_com_o_mesmo_nome(): void
    {
        $this->logarComoB();

        $this->post(route('perfis-acesso.store'), ['name' => self::NOME_A, 'permissoes' => ['produto.ver']])
            ->assertRedirect(route('perfis-acesso.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('roles', ['name' => self::NOME_A, 'rede_id' => $this->b['rede']->id]);
        $this->perfilAIntacto();
    }

    public function test_perfil_criado_nasce_na_rede_do_usuario(): void
    {
        $this->logarComoB();

        $this->post(route('perfis-acesso.store'), ['name' => 'Gerente Novo', 'permissoes' => []]);

        $this->assertDatabaseHas('roles', ['name' => 'Gerente Novo', 'rede_id' => $this->b['rede']->id]);
    }

    /** @return array<string, array{string}> */
    public static function nomesReservados(): array
    {
        return ['Admin' => ['Admin'], 'admin' => ['admin'], 'ADMIN' => ['ADMIN']];
    }

    #[DataProvider('nomesReservados')]
    public function test_criar_perfil_admin_e_recusado_na_validacao(string $nome): void
    {
        $this->logarComoB();

        $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), ['name' => $nome, 'permissoes' => []])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)
            ->whereRaw('lower(name) = ?', ['admin'])->count());
    }

    public function test_renomear_perfil_para_admin_e_recusado_na_validacao(): void
    {
        $this->logarComoB();
        $perfil = PerfilAcesso::create(['name' => 'Gerente B']);

        $this->from(route('perfis-acesso.edit', $perfil))
            ->put(route('perfis-acesso.update', $perfil), ['name' => 'admin', 'permissoes' => []])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Gerente B']);
    }

    public function test_nome_duplicado_na_mesma_rede_e_recusado(): void
    {
        $this->logarComoB();
        PerfilAcesso::create(['name' => 'Gerente B']);

        $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), ['name' => 'Gerente B', 'permissoes' => []])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)
            ->where('name', 'Gerente B')->count());
    }

    public function test_validacao_do_nome_nao_revela_perfil_de_outra_rede(): void
    {
        $this->logarComoB();

        $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), ['name' => self::NOME_A, 'permissoes' => []])
            ->assertSessionHasNoErrors();
    }

    public function test_admin_de_sistema_nao_e_editavel_nem_excluivel_por_nenhuma_rede(): void
    {
        $admin = PerfilAcesso::admin();

        foreach ([$this->a, $this->b] as $contexto) {
            $this->actingAs($contexto['usuario']);
            session(['empresas_atuais' => [$contexto['empresa']->id]]);

            $this->get(route('perfis-acesso.edit', $admin->id))->assertForbidden();
            $this->put(route('perfis-acesso.update', $admin->id), ['name' => 'Admin', 'permissoes' => []])->assertForbidden();
            $this->delete(route('perfis-acesso.destroy', $admin->id))->assertForbidden();
            $this->get(route('perfis-acesso.show', $admin->id))->assertOk();
        }

        $this->assertDatabaseHas('roles', ['id' => $admin->id, 'name' => 'Admin', 'rede_id' => null]);
    }

    public function test_usuario_sem_permissao_recebe_403_nas_rotas_mutaveis(): void
    {
        $perfil = PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->create([
            'name' => 'Alvo A', 'guard_name' => 'web', 'rede_id' => $this->a['rede']->id,
        ]);
        $papel = $this->garantirRole('Profissional', $this->a['rede']);
        $papel->syncPermissions(['cliente.ver']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $comum = $this->criarUsuarioComum($this->a['rede'], $this->a['empresa'], 'Profissional');
        $this->actingAs($comum);
        session(['empresas_atuais' => [$this->a['empresa']->id]]);

        $this->post(route('perfis-acesso.store'), ['name' => 'X', 'permissoes' => []])->assertForbidden();
        $this->put(route('perfis-acesso.update', $perfil->id), ['name' => 'Y', 'permissoes' => []])->assertForbidden();
        $this->delete(route('perfis-acesso.destroy', $perfil->id))->assertForbidden();

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Alvo A']);
    }

    // ── Policy direta (defesa em profundidade alem do 404 do escopo) ───────

    private function perfilAFora(): PerfilAcesso
    {
        return PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->findOrFail($this->perfilA->id);
    }

    /** @return array<string, array{string}> */
    public static function acoesDeLeituraEEscrita(): array
    {
        return ['view' => ['view'], 'update' => ['update'], 'delete' => ['delete']];
    }

    #[DataProvider('acoesDeLeituraEEscrita')]
    public function test_policy_nega_perfil_de_outra_rede_ao_admin_de_b(string $acao): void
    {
        $this->assertTrue($this->b['usuario']->can('papel.ver'));
        $this->assertTrue(Gate::forUser($this->a['usuario'])->allows($acao, $this->perfilAFora()));

        $this->assertTrue(Gate::forUser($this->b['usuario'])->denies($acao, $this->perfilAFora()));
    }

    public function test_policy_aceita_rede_do_usuario_mesmo_sem_cast_inteiro(): void
    {
        $usuario = Usuario::withoutGlobalScopes()->findOrFail($this->a['usuario']->id);
        $usuario->setAttribute('rede_id', (string) $this->a['rede']->id);

        $this->assertTrue(Gate::forUser($usuario)->allows('update', $this->perfilAFora()));
    }

    // ── rede_id vindo do payload e ignorado ────────────────────────────────

    public function test_rede_id_no_payload_do_store_e_ignorado(): void
    {
        $this->logarComoB();

        $this->post(route('perfis-acesso.store'), [
            'name' => 'Perfil Com Rede Forcada',
            'permissoes' => [],
            'rede_id' => $this->a['rede']->id,
        ]);

        $this->assertDatabaseHas('roles', ['name' => 'Perfil Com Rede Forcada', 'rede_id' => $this->b['rede']->id]);
        $this->assertDatabaseMissing('roles', ['name' => 'Perfil Com Rede Forcada', 'rede_id' => $this->a['rede']->id]);
    }

    public function test_rede_id_no_payload_do_update_e_ignorado(): void
    {
        $this->logarComoB();
        $perfilB = PerfilAcesso::query()->create(['name' => 'Perfil B', 'guard_name' => 'web', 'rede_id' => $this->b['rede']->id]);

        $this->put(route('perfis-acesso.update', $perfilB->id), [
            'name' => 'Perfil B Renomeado',
            'permissoes' => [],
            'rede_id' => $this->a['rede']->id,
        ]);

        $this->assertDatabaseHas('roles', ['id' => $perfilB->id, 'name' => 'Perfil B Renomeado', 'rede_id' => $this->b['rede']->id]);
    }
}
