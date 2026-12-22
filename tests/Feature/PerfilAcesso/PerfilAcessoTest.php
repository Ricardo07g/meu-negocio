<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Cobre o modulo PerfilAcesso (CRUD de PerfilAcesso + atribuicao de
 * permissoes), exercitando os endpoints reais `perfis-acesso.*`.
 *
 * Admin (criarRedeAutenticada) tem todas as permissoes via PermissaoSeeder,
 * entao passa as Policies/Requests. O caso de 403 usa um usuario comum
 * sem `papel.*`.
 */
class PerfilAcessoTest extends TestCase
{
    use RefreshDatabase;

    private function esquecerCachePermissoes(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Perfis de todas as redes: para afirmar que algo NAO existe em lugar nenhum. */
    private function perfisDeTodasAsRedes(): Builder
    {
        return PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class);
    }

    public function test_admin_lista_perfis(): void
    {
        $this->criarRedeAutenticada();

        $response = $this->get(route('perfis-acesso.index'));

        $response->assertOk();
        $response->assertViewIs('perfilacesso::index');
        $response->assertViewHas('perfis');
    }

    public function test_admin_cria_perfil_com_permissoes(): void
    {
        $this->criarRedeAutenticada();

        $permissoes = ['cliente.ver', 'cliente.criar'];

        $response = $this->post(route('perfis-acesso.store'), [
            'name' => 'Atendente Loja',
            'permissoes' => $permissoes,
        ]);

        $response->assertRedirect(route('perfis-acesso.index'));
        $response->assertSessionHas('sucesso');

        $this->esquecerCachePermissoes();

        $perfil = PerfilAcesso::where('name', 'Atendente Loja')->first();
        $this->assertNotNull($perfil);
        $this->assertEqualsCanonicalizing(
            $permissoes,
            $perfil->permissions->pluck('name')->all(),
        );
    }

    public function test_admin_cria_perfil_sem_permissoes(): void
    {
        $this->criarRedeAutenticada();

        $response = $this->post(route('perfis-acesso.store'), [
            'name' => 'Perfil Vazio',
        ]);

        $response->assertRedirect(route('perfis-acesso.index'));

        $this->esquecerCachePermissoes();
        $perfil = PerfilAcesso::where('name', 'Perfil Vazio')->first();
        $this->assertNotNull($perfil);
        $this->assertCount(0, $perfil->permissions);
    }

    public function test_admin_edita_permissoes_do_perfil(): void
    {
        $this->criarRedeAutenticada();

        $perfil = PerfilAcesso::create(['name' => 'Recepcao Teste', 'guard_name' => 'web']);
        $perfil->syncPermissions(['cliente.ver']);
        $this->esquecerCachePermissoes();

        $response = $this->put(route('perfis-acesso.update', $perfil), [
            'name' => 'Recepcao Teste',
            'permissoes' => ['cliente.ver', 'cliente.editar', 'agendamento.ver'],
        ]);

        $response->assertRedirect(route('perfis-acesso.index'));
        $response->assertSessionHas('sucesso');

        $this->esquecerCachePermissoes();
        $perfil->refresh();

        $this->assertEqualsCanonicalizing(
            ['cliente.ver', 'cliente.editar', 'agendamento.ver'],
            $perfil->permissions->pluck('name')->all(),
        );
    }

    public function test_admin_renomeia_perfil(): void
    {
        $this->criarRedeAutenticada();

        $perfil = PerfilAcesso::create(['name' => 'Nome Antigo', 'guard_name' => 'web']);
        $this->esquecerCachePermissoes();

        $response = $this->put(route('perfis-acesso.update', $perfil), [
            'name' => 'Nome Novo',
        ]);

        $response->assertRedirect(route('perfis-acesso.index'));
        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Nome Novo']);
        $this->assertDatabaseMissing('roles', ['name' => 'Nome Antigo']);
    }

    public function test_perfil_admin_nao_pode_ser_editado(): void
    {
        $this->criarRedeAutenticada();
        $admin = PerfilAcesso::admin();

        $response = $this->get(route('perfis-acesso.edit', $admin));

        $response->assertForbidden();
    }

    public function test_perfil_admin_nao_pode_ser_atualizado(): void
    {
        $this->criarRedeAutenticada();
        $admin = PerfilAcesso::admin();

        $response = $this->put(route('perfis-acesso.update', $admin), [
            'name' => 'Admin',
            'permissoes' => ['cliente.ver'],
        ]);

        $response->assertForbidden();
    }

    public function test_perfil_admin_nao_pode_ser_excluido(): void
    {
        $this->criarRedeAutenticada();
        $admin = PerfilAcesso::admin();

        $response = $this->delete(route('perfis-acesso.destroy', $admin));

        $response->assertForbidden();
        $this->assertDatabaseHas('roles', ['id' => $admin->id, 'name' => 'Admin']);
    }

    public function test_nome_duplicado_e_rejeitado_na_criacao(): void
    {
        $contexto = $this->criarRedeAutenticada();
        PerfilAcesso::create(['name' => 'Financeiro Teste', 'guard_name' => 'web']);

        // Mesmo nome na MESMA rede: a regra unique (por rede) barra antes de chegar ao banco.
        // (O nome "Admin" e outro caso — nome reservado —, coberto nos testes de variacao.)
        $response = $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), [
                'name' => 'Financeiro Teste',
                'permissoes' => [],
            ]);

        $response->assertSessionHasErrors(['name' => __('validation.unique', ['attribute' => 'name'])]);
        $this->assertSame(1, $this->perfisDeTodasAsRedes()
            ->where('rede_id', $contexto['rede']->id)
            ->where('name', 'Financeiro Teste')
            ->count());
    }

    /** @return array<string, array{string}> */
    public static function variacoesDoNomeAdmin(): array
    {
        return [
            'acento' => ['Ádmin'],
            'espacos nas pontas' => [' admin '],
            'I turco com ponto' => ['ADMİN'],
            'espaco de largura zero' => ["Ad\u{200B}min"],
            'hifen invisivel' => ["Ad\u{00AD}min"],
            'largura total' => ["\u{FF41}\u{FF44}\u{FF4D}\u{FF49}\u{FF4E}"],
        ];
    }

    #[DataProvider('variacoesDoNomeAdmin')]
    public function test_variacao_do_nome_admin_e_rejeitada_na_validacao(string $nome): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), ['name' => $nome, 'permissoes' => []])
            ->assertSessionHasErrors(['name' => 'O nome "Admin" é reservado ao perfil de sistema.']);

        $this->assertSame(0, $this->perfisDeTodasAsRedes()->where('rede_id', $contexto['rede']->id)->count());
    }

    public function test_nome_enviado_como_lista_e_erro_de_validacao_e_nao_500(): void
    {
        $this->criarRedeAutenticada();
        $perfil = PerfilAcesso::create(['name' => 'Recepcao Lista', 'guard_name' => 'web']);

        $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), ['name' => ['x'], 'permissoes' => []])
            ->assertRedirect(route('perfis-acesso.create'))
            ->assertSessionHasErrors('name');

        $this->from(route('perfis-acesso.edit', $perfil))
            ->put(route('perfis-acesso.update', $perfil), ['name' => ['x']])
            ->assertRedirect(route('perfis-acesso.edit', $perfil))
            ->assertSessionHasErrors('name');

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Recepcao Lista']);
    }

    public function test_nome_duplicado_e_rejeitado_na_edicao(): void
    {
        $this->criarRedeAutenticada();

        $existente = PerfilAcesso::create(['name' => 'Financeiro Teste', 'guard_name' => 'web']);
        $outro = PerfilAcesso::create(['name' => 'Marketing Teste', 'guard_name' => 'web']);
        $this->esquecerCachePermissoes();

        // Tentar renomear "Marketing Teste" para um nome ja usado.
        $response = $this->from(route('perfis-acesso.edit', $outro))
            ->put(route('perfis-acesso.update', $outro), [
                'name' => 'Financeiro Teste',
            ]);

        $response->assertSessionHasErrors('name');
        $this->assertDatabaseHas('roles', ['id' => $outro->id, 'name' => 'Marketing Teste']);
        $this->assertDatabaseHas('roles', ['id' => $existente->id, 'name' => 'Financeiro Teste']);
    }

    public function test_edicao_mantendo_proprio_nome_e_permitida(): void
    {
        $this->criarRedeAutenticada();

        $perfil = PerfilAcesso::create(['name' => 'Estoquista', 'guard_name' => 'web']);
        $perfil->syncPermissions(['movimento_estoque.ver']);
        $this->esquecerCachePermissoes();

        // Mesmo nome, so muda permissoes -> unique deve ignorar o proprio id.
        $response = $this->put(route('perfis-acesso.update', $perfil), [
            'name' => 'Estoquista',
            'permissoes' => ['movimento_estoque.ver', 'produto.ver'],
        ]);

        $response->assertSessionDoesntHaveErrors('name');
        $response->assertRedirect(route('perfis-acesso.index'));
    }

    public function test_permissao_inexistente_e_rejeitada(): void
    {
        $this->criarRedeAutenticada();

        $response = $this->from(route('perfis-acesso.create'))
            ->post(route('perfis-acesso.store'), [
                'name' => 'Perfil Invalido',
                'permissoes' => ['permissao.que.nao.existe'],
            ]);

        $response->assertSessionHasErrors('permissoes.0');
        $this->assertNull($this->perfisDeTodasAsRedes()->where('name', 'Perfil Invalido')->first());
    }

    public function test_usuario_sem_permissao_recebe_403_ao_listar(): void
    {
        $contexto = $this->criarRedeAutenticada();

        // Papel comum sem `papel.*`.
        $papel = $this->garantirRole('Profissional', $contexto['rede']);
        $papel->syncPermissions(['cliente.ver']);
        $this->esquecerCachePermissoes();

        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Profissional');

        $this->actingAs($comum);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        $this->get(route('perfis-acesso.index'))->assertForbidden();
    }

    public function test_usuario_sem_permissao_recebe_403_ao_criar(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $papel = $this->garantirRole('Profissional', $contexto['rede']);
        $papel->syncPermissions(['cliente.ver']);
        $this->esquecerCachePermissoes();

        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Profissional');

        $this->actingAs($comum);
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        $response = $this->post(route('perfis-acesso.store'), [
            'name' => 'Tentativa Indevida',
            'permissoes' => [],
        ]);

        $response->assertForbidden();
        $this->assertNull($this->perfisDeTodasAsRedes()->where('name', 'Tentativa Indevida')->first());
    }

    public function test_permissoes_agrupadas_disponiveis_no_create(): void
    {
        $this->criarRedeAutenticada();

        // Garante que ha permissoes seedadas para agrupar.
        $this->assertGreaterThan(0, Permissao::count());

        $response = $this->get(route('perfis-acesso.create'));

        $response->assertOk();
        $response->assertViewHas('permissoes');
    }
}
