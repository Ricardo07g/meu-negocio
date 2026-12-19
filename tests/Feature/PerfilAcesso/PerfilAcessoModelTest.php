<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Exceptions\NegocioException;
use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\UsuarioFactory;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Exceptions\{RoleAlreadyExists, RoleDoesNotExist};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Perfis de acesso por rede: cada rede enxerga os proprios perfis mais o Admin de
 * sistema (rede_id nulo), e o cache unico de permissoes do Spatie serve todas as redes.
 */
class PerfilAcessoModelTest extends TestCase
{
    use RefreshDatabase;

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
    private function perfilDaRede(Rede $rede, string $nome, array $permissoes = []): PerfilAcesso
    {
        $perfil = PerfilAcesso::query()->create(['name' => $nome, 'guard_name' => 'web', 'rede_id' => $rede->id]);
        $perfil->syncPermissions($permissoes);

        return $perfil;
    }

    /** Perfil sem rede que nao e o Admin: so existe como sobra da migracao (backfill). */
    private function perfilOrfao(string $nome): int
    {
        return DB::table('roles')->insertGetId([
            'name' => $nome, 'guard_name' => 'web', 'rede_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function usuarioCom(array $contexto, PerfilAcesso $perfil): Usuario
    {
        $usuario = UsuarioFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
        ]);
        $usuario->assignRole($perfil);

        return $usuario;
    }

    // ── Escopo ─────────────────────────────────────────────────────────────

    public function test_usuario_logado_ve_os_perfis_da_propria_rede_e_o_admin_de_sistema(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao A');
        $this->perfilDaRede($this->b['rede'], 'Recepcao B');
        $this->perfilOrfao('Sem Rede');

        $this->actingAs($this->a['usuario']);

        $this->assertEqualsCanonicalizing(['Admin', 'Recepcao A'], PerfilAcesso::all()->pluck('name')->all());
    }

    public function test_sem_usuario_logado_ve_todos_os_perfis(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao A');
        $this->perfilDaRede($this->b['rede'], 'Recepcao B');

        $this->assertSame(DB::table('roles')->count(), PerfilAcesso::count());
        $this->assertEqualsCanonicalizing(['Admin', 'Recepcao A', 'Recepcao B'], PerfilAcesso::pluck('name')->all());
    }

    public function test_escopo_vale_nos_perfis_carregados_pelo_usuario(): void
    {
        $usuarioA = $this->usuarioCom($this->a, $this->perfilDaRede($this->a['rede'], 'Recepcao'));
        $this->usuarioCom($this->b, $this->perfilDaRede($this->b['rede'], 'Recepcao'));

        $this->actingAs($this->a['usuario']);

        $ids = Usuario::withoutGlobalScopes()
            ->whereHas('roles', fn ($q) => $q->where('roles.name', 'Recepcao'))
            ->pluck('id')
            ->all();

        $this->assertSame([$usuarioA->id], $ids);
    }

    // ── Criacao ────────────────────────────────────────────────────────────

    public function test_criar_perfil_logado_preenche_a_rede_do_usuario(): void
    {
        $this->actingAs($this->a['usuario']);

        $perfil = PerfilAcesso::create(['name' => 'Gerente']);

        $this->assertSame($this->a['rede']->id, $perfil->rede_id);
        $this->assertSame($this->a['rede']->id, (int) DB::table('roles')->where('id', $perfil->id)->value('rede_id'));
    }

    public function test_mesmo_nome_em_redes_diferentes_e_permitido(): void
    {
        $this->actingAs($this->a['usuario']);
        $gerenteA = PerfilAcesso::create(['name' => 'Gerente']);

        $this->actingAs($this->b['usuario']);
        $gerenteB = PerfilAcesso::create(['name' => 'Gerente']);

        $this->assertNotSame($gerenteA->id, $gerenteB->id);
        $this->assertSame($this->a['rede']->id, $gerenteA->rede_id);
        $this->assertSame($this->b['rede']->id, $gerenteB->rede_id);
    }

    public function test_mesmo_nome_com_rede_explicita_sem_usuario_logado_e_permitido(): void
    {
        $gerenteA = PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->a['rede']->id]);
        $gerenteB = PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->b['rede']->id]);

        $this->assertSame($this->a['rede']->id, $gerenteA->rede_id);
        $this->assertSame($this->b['rede']->id, $gerenteB->rede_id);
    }

    public function test_nome_repetido_na_mesma_rede_e_recusado(): void
    {
        PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->a['rede']->id]);

        $this->expectException(RoleAlreadyExists::class);

        PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->a['rede']->id]);
    }

    // ── rede_id: imutavel e restrito ao dono ───────────────────────────────

    public function test_rede_do_perfil_nao_pode_ser_alterada(): void
    {
        $perfil = $this->perfilDaRede($this->a['rede'], 'Gerente');

        foreach ([$this->b['rede']->id, null] as $novaRede) {
            $recusou = false;

            try {
                $perfil->update(['rede_id' => $novaRede]);
            } catch (NegocioException $e) {
                $recusou = true;
                $this->assertStringContainsString('não pode ser alterada', $e->getMessage());
            }

            $this->assertTrue($recusou, 'Trocar a rede de um perfil deveria ser recusado.');
        }

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'rede_id' => $this->a['rede']->id]);
    }

    public function test_atualizar_perfil_sem_mexer_na_rede_continua_permitido(): void
    {
        $perfil = $this->perfilDaRede($this->a['rede'], 'Gerente');

        $perfil->update(['name' => 'Gerente Geral']);

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Gerente Geral', 'rede_id' => $this->a['rede']->id]);
    }

    public function test_logado_nao_cria_perfil_em_outra_rede(): void
    {
        $this->actingAs($this->a['usuario']);

        try {
            PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->b['rede']->id]);
            $this->fail('Criar perfil em outra rede deveria ser recusado.');
        } catch (NegocioException) {
        }

        try {
            PerfilAcesso::query()->create(['name' => 'Gerente', 'guard_name' => 'web', 'rede_id' => $this->b['rede']->id]);
            $this->fail('Criar perfil em outra rede (create do builder) deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertSame(0, DB::table('roles')->where('name', 'Gerente')->count());
    }

    public function test_logado_cria_perfil_na_propria_rede_com_rede_explicita(): void
    {
        $this->actingAs($this->a['usuario']);

        $perfil = PerfilAcesso::create(['name' => 'Gerente', 'rede_id' => $this->a['rede']->id]);

        $this->assertSame($this->a['rede']->id, $perfil->rede_id);
    }

    public function test_rede_zero_preenche_a_rede_do_usuario_logado(): void
    {
        $this->actingAs($this->a['usuario']);

        $perfil = PerfilAcesso::query()->create(['name' => 'Gerente', 'guard_name' => 'web', 'rede_id' => 0]);

        $this->assertSame($this->a['rede']->id, $perfil->rede_id);
    }

    // ── Escopo: fecha quando nao ha rede para comparar ─────────────────────

    public function test_usuario_logado_sem_rede_ve_somente_o_admin_de_sistema(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao A');

        $this->actingAs(new Usuario(['nome' => 'Sem rede']));

        $this->assertSame(['Admin'], PerfilAcesso::pluck('name')->all());
    }

    public function test_autenticavel_que_nao_e_usuario_ve_somente_o_admin_de_sistema(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao A');

        $this->actingAs(new GenericUser(['id' => 1, 'rede_id' => $this->a['rede']->id]));

        $this->assertSame(['Admin'], PerfilAcesso::pluck('name')->all());
    }

    public function test_rede_do_usuario_logado_e_convertida_para_inteiro(): void
    {
        $usuario = new Usuario;
        $usuario->setRawAttributes(['rede_id' => (string) $this->a['rede']->id]);
        $this->actingAs($usuario);

        $this->assertSame($this->a['rede']->id, PerfilDaRedeScope::redeDoUsuarioLogado());
    }

    // ── Nome reservado ─────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function nomesDeAdmin(): array
    {
        return ['Admin' => ['Admin'], 'admin' => ['admin'], 'ADMIN' => ['ADMIN']];
    }

    /**
     * Grafias que se leem como "admin" na tela: acento, espacos, I turco, caracteres
     * invisiveis, largura total e letra de outro alfabeto.
     *
     * @return array<string, array{string}>
     */
    public static function variacoesDoNomeAdmin(): array
    {
        return [
            'acento' => ['Ádmin'],
            'espacos nas pontas' => [' admin '],
            'I turco com ponto' => ['ADMİN'],
            'espaco de largura zero' => ["Ad\u{200B}min"],
            'espaco inquebravel' => ["Ad\u{00A0}min"],
            'hifen invisivel' => ["Ad\u{00AD}min"],
            'acento combinante' => ["A\u{0301}dmin"],
            'largura total' => ["\u{FF41}\u{FF44}\u{FF4D}\u{FF49}\u{FF4E}"],
            'A cirilico' => ["\u{0410}dmin"],
        ];
    }

    #[DataProvider('variacoesDoNomeAdmin')]
    public function test_variacao_do_nome_admin_e_reservada(string $nome): void
    {
        $this->assertTrue(PerfilAcesso::nomeReservado($nome));
        $this->actingAs($this->a['usuario']);

        try {
            PerfilAcesso::create(['name' => $nome]);
            $this->fail('Perfil de rede com variacao do nome Admin deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertStringContainsString('reservado', $e->getMessage());
        }

        $perfil = $this->perfilDaRede($this->a['rede'], 'Gerente');

        try {
            $perfil->update(['name' => $nome]);
            $this->fail('Renomear perfil para variacao do nome Admin deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertSame(1, DB::table('roles')->whereNotNull('rede_id')->count());
    }

    public function test_nome_que_so_comeca_com_admin_nao_e_reservado(): void
    {
        $this->assertFalse(PerfilAcesso::nomeReservado('Admin Financeiro'));
        $this->assertFalse(PerfilAcesso::nomeReservado('Administrativo'));
    }

    #[DataProvider('nomesDeAdmin')]
    public function test_perfil_de_rede_chamado_admin_e_recusado(string $nome): void
    {
        $this->actingAs($this->a['usuario']);

        try {
            PerfilAcesso::create(['name' => $nome, 'rede_id' => $this->a['rede']->id]);
            $this->fail("Perfil de rede chamado {$nome} deveria ser recusado.");
        } catch (NegocioException) {
        }

        $this->assertSame(0, DB::table('roles')->whereNotNull('rede_id')->whereRaw('lower(name) = ?', ['admin'])->count());
    }

    public function test_admin_em_outra_caixa_criado_logado_e_recusado(): void
    {
        $this->actingAs($this->a['usuario']);

        try {
            PerfilAcesso::create(['name' => 'admin']);
            $this->fail('Perfil "admin" criado por uma rede deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertSame(1, DB::table('roles')->whereRaw('lower(name) = ?', ['admin'])->count());
    }

    public function test_perfil_de_rede_nao_pode_ser_renomeado_para_admin(): void
    {
        $perfil = $this->perfilDaRede($this->a['rede'], 'Gerente');

        try {
            $perfil->update(['name' => 'ADMIN']);
            $this->fail('Renomear perfil de rede para "ADMIN" deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertDatabaseHas('roles', ['id' => $perfil->id, 'name' => 'Gerente']);
    }

    public function test_segundo_admin_de_sistema_e_recusado(): void
    {
        try {
            PerfilAcesso::query()->create(['name' => 'Admin', 'guard_name' => 'web']);
            $this->fail('Um segundo Admin de sistema deveria ser recusado.');
        } catch (RoleAlreadyExists) {
        }

        try {
            PerfilAcesso::create(['name' => 'Admin']);
            $this->fail('Um segundo Admin de sistema (via create do Spatie) deveria ser recusado.');
        } catch (RoleAlreadyExists) {
        }

        $this->assertSame(1, DB::table('roles')->whereNull('rede_id')->where('name', 'Admin')->count());
    }

    public function test_segundo_admin_de_sistema_e_recusado_com_usuario_logado(): void
    {
        $this->actingAs($this->a['usuario']);

        try {
            PerfilAcesso::create(['name' => 'Admin']);
            $this->fail('Um segundo Admin de sistema deveria ser recusado.');
        } catch (RoleAlreadyExists) {
        }

        $this->assertSame(1, DB::table('roles')->where('name', 'Admin')->count());
    }

    public function test_perfil_sem_rede_com_nome_repetido_e_recusado(): void
    {
        // So o Admin nasce sem rede; qualquer outro perfil sem rede e recusado logo na criacao.
        try {
            PerfilAcesso::query()->create(['name' => 'Sem Rede', 'guard_name' => 'web']);
            $this->fail('Perfil sem rede que nao e o Admin deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertStringContainsString('precisa de uma rede', $e->getMessage());
        }

        try {
            PerfilAcesso::create(['name' => 'Sem Rede']);
            $this->fail('Perfil sem rede (via create do Spatie) deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertSame(0, DB::table('roles')->where('name', 'Sem Rede')->count());
    }

    // ── Resolvedores explicitos ────────────────────────────────────────────

    public function test_resolvedores_nao_dependem_do_usuario_logado(): void
    {
        $recepcaoA = $this->perfilDaRede($this->a['rede'], 'Recepcao');

        $this->actingAs($this->b['usuario']);

        // O escopo de B esconde o perfil de A...
        $this->assertNull(PerfilAcesso::find($recepcaoA->id));

        // ...mas os resolvedores explicitos nao dependem de quem esta logado.
        $this->assertTrue(PerfilAcesso::daRede($this->a['rede']->id, 'Recepcao')->is($recepcaoA));

        $admin = PerfilAcesso::admin();
        $this->assertNull($admin->rede_id);
        $this->assertSame(PerfilAcesso::ADMIN, $admin->name);
        $this->assertSame('web', $admin->guard_name);
    }

    public function test_da_rede_nao_devolve_perfil_de_outra_rede(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao');

        $this->expectException(ModelNotFoundException::class);

        PerfilAcesso::daRede($this->b['rede']->id, 'Recepcao');
    }

    public function test_admin_de_qualquer_rede_tem_o_perfil_admin(): void
    {
        foreach ([$this->a, $this->b] as $contexto) {
            $this->actingAs($contexto['usuario']);
            $usuario = Usuario::findOrFail($contexto['usuario']->id);

            $this->assertTrue($usuario->hasRole('Admin'));
            $this->assertTrue($usuario->roles->sole()->is(PerfilAcesso::admin()));
            $this->assertTrue($usuario->can('papel.ver'));
        }
    }

    // ── Cache de permissoes (unico para todas as redes) ────────────────────

    public function test_relacao_roles_da_permissao_ignora_o_escopo(): void
    {
        $recepcaoA = $this->perfilDaRede($this->a['rede'], 'Recepcao', ['cliente.ver']);
        $recepcaoB = $this->perfilDaRede($this->b['rede'], 'Recepcao', ['cliente.ver']);

        $this->actingAs($this->a['usuario']);

        $ids = Permissao::where('name', 'cliente.ver')->firstOrFail()->roles()->pluck('roles.id')->all();

        $this->assertContains($recepcaoA->id, $ids);
        $this->assertContains($recepcaoB->id, $ids);
    }

    public function test_cache_aquecido_pela_rede_a_mantem_as_permissoes_da_rede_b(): void
    {
        [$usuarioA, $usuarioB] = $this->usuariosComPermissoesDiferentes();

        $this->aquecerCacheComo($usuarioA, 'cliente.ver', 'produto.ver');

        $this->actingAs($usuarioB);
        $this->assertTrue($usuarioB->can('produto.ver'));
        $this->assertFalse($usuarioB->can('cliente.ver'));
    }

    public function test_cache_aquecido_pela_rede_b_mantem_as_permissoes_da_rede_a(): void
    {
        [$usuarioA, $usuarioB] = $this->usuariosComPermissoesDiferentes();

        $this->aquecerCacheComo($usuarioB, 'produto.ver', 'cliente.ver');

        $this->actingAs($usuarioA);
        $this->assertTrue($usuarioA->can('cliente.ver'));
        $this->assertFalse($usuarioA->can('produto.ver'));
    }

    /**
     * Perfis de MESMO nome nas duas redes, com permissoes diferentes.
     *
     * @return array{Usuario, Usuario}
     */
    private function usuariosComPermissoesDiferentes(): array
    {
        $usuarioA = $this->usuarioCom($this->a, $this->perfilDaRede($this->a['rede'], 'Recepcao', ['cliente.ver']));
        $usuarioB = $this->usuarioCom($this->b, $this->perfilDaRede($this->b['rede'], 'Recepcao', ['produto.ver']));

        return [$usuarioA, $usuarioB];
    }

    private function aquecerCacheComo(Usuario $usuario, string $temPermissao, string $naoTem): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $this->actingAs($usuario);
        $this->assertTrue($usuario->can($temPermissao));
        $this->assertFalse($usuario->can($naoTem));
        $this->assertTrue($registrar->getCacheRepository()->has($registrar->cacheKey));

        // A proxima leitura vem do store de cache, como numa outra requisicao.
        $registrar->clearPermissionsCollection();
    }

    // ── Busca por nome sem usuario logado: falha fechada ───────────────────

    public function test_sem_login_busca_por_nome_so_resolve_o_admin_de_sistema(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao');
        $this->perfilDaRede($this->b['rede'], 'Recepcao');

        $this->assertSame(PerfilAcesso::admin()->id, PerfilAcesso::findByName('Admin')->id);

        $this->expectException(RoleDoesNotExist::class);
        PerfilAcesso::findByName('Recepcao');
    }

    public function test_sem_login_find_or_create_nao_reaproveita_perfil_de_rede(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao');

        $this->assertSame(PerfilAcesso::admin()->id, PerfilAcesso::findOrCreate('Admin')->id);

        // Sem login nao ha rede: nao reaproveita o perfil da rede A nem cria um perfil sem dono.
        try {
            PerfilAcesso::findOrCreate('Recepcao');
            $this->fail('Sem login, findOrCreate de perfil que nao e o Admin deveria ser recusado.');
        } catch (NegocioException) {
        }

        $this->assertSame(1, DB::table('roles')->where('name', 'Recepcao')->count());
        $this->assertSame(0, DB::table('roles')->whereNull('rede_id')->where('name', 'Recepcao')->count());
    }

    public function test_sem_login_perfil_orfao_nao_e_resolvido_por_nome(): void
    {
        $this->perfilOrfao('Orfao');
        $usuario = UsuarioFactory::new()->create([
            'rede_id' => $this->a['rede']->id,
            'empresa_id' => $this->a['empresa']->id,
        ]);

        try {
            PerfilAcesso::findByName('Orfao');
            $this->fail('Sem login, perfil orfao nao deveria ser resolvido por nome.');
        } catch (RoleDoesNotExist) {
        }

        try {
            $usuario->assignRole('Orfao');
            $this->fail('Sem login, assignRole de perfil orfao deveria ser recusado.');
        } catch (RoleDoesNotExist) {
        }

        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $usuario->id)->count());
    }

    public function test_sem_login_assign_role_por_nome_nao_pega_perfil_de_rede(): void
    {
        $this->perfilDaRede($this->a['rede'], 'Recepcao');
        $usuario = UsuarioFactory::new()->create([
            'rede_id' => $this->b['rede']->id,
            'empresa_id' => $this->b['empresa']->id,
        ]);

        $usuario->assignRole('Admin');
        $this->assertTrue($usuario->fresh()->hasRole('Admin'));

        $this->expectException(RoleDoesNotExist::class);
        $usuario->syncRoles(['Recepcao']);
    }

    public function test_busca_por_id_continua_funcionando_sem_login(): void
    {
        $perfil = $this->perfilDaRede($this->a['rede'], 'Recepcao');

        $this->assertSame($perfil->id, PerfilAcesso::findById($perfil->id)->id);
    }

    public function test_logado_busca_por_nome_resolve_o_perfil_da_propria_rede(): void
    {
        $daA = $this->perfilDaRede($this->a['rede'], 'Recepcao');
        $this->perfilDaRede($this->b['rede'], 'Recepcao');

        $this->actingAs($this->a['usuario']);

        $this->assertSame($daA->id, PerfilAcesso::findByName('Recepcao')->id);
    }
}
