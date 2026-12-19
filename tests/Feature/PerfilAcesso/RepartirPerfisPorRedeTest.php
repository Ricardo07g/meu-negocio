<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Support\RepartirPerfisPorRede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

class RepartirPerfisPorRedeTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private function criarPerfil(string $nome, ?int $redeId = null, array $permissoes = []): int
    {
        $id = DB::table('roles')->insertGetId([
            'name' => $nome,
            'guard_name' => 'web',
            'rede_id' => $redeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($permissoes as $permissao) {
            $permissaoId = DB::table('permissions')->where('name', $permissao)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $permissao,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('role_has_permissions')->insert(['permission_id' => $permissaoId, 'role_id' => $id]);
        }

        return $id;
    }

    private function vincular(int $perfilId, Usuario $usuario): void
    {
        DB::table('model_has_roles')->insert([
            'role_id' => $perfilId,
            'model_type' => (new Usuario)->getMorphClass(),
            'model_id' => $usuario->id,
        ]);
    }

    private function redeDoPerfil(int $perfilId): ?int
    {
        $rede = DB::table('roles')->where('id', $perfilId)->value('rede_id');

        return $rede === null ? null : (int) $rede;
    }

    public function test_perfil_usado_por_uma_rede_recebe_o_rede_id_dela(): void
    {
        $a = $this->criarRede('a');
        $perfil = $this->criarPerfil('Recepcao', null, ['clientes.ver']);
        $this->vincular($perfil, $a['usuario']);

        (new RepartirPerfisPorRede)();

        $this->assertSame($a['rede']->id, $this->redeDoPerfil($perfil));
        $this->assertSame(1, DB::table('roles')->where('name', 'Recepcao')->count());
    }

    public function test_perfil_usado_por_duas_redes_fica_na_menor_e_clona_para_a_outra(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $perfil = $this->criarPerfil('Recepcao', null, ['clientes.ver', 'clientes.criar']);
        $this->vincular($perfil, $a['usuario']);
        $this->vincular($perfil, $b['usuario']);

        (new RepartirPerfisPorRede)();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame($a['rede']->id, $this->redeDoPerfil($perfil));

        $clone = DB::table('roles')->where('name', 'Recepcao')->where('rede_id', $b['rede']->id)->first();
        $this->assertNotNull($clone);
        $this->assertNotSame($perfil, (int) $clone->id);
        $this->assertSame('web', $clone->guard_name);
        $this->assertSame(2, DB::table('roles')->where('name', 'Recepcao')->count());

        $this->assertEqualsCanonicalizing(
            DB::table('role_has_permissions')->where('role_id', $perfil)->pluck('permission_id')->all(),
            DB::table('role_has_permissions')->where('role_id', $clone->id)->pluck('permission_id')->all(),
        );

        $perfisDe = fn (Usuario $u): array => DB::table('model_has_roles')
            ->where('model_type', (new Usuario)->getMorphClass())
            ->where('model_id', $u->id)
            ->pluck('role_id')->map(fn ($i) => (int) $i)->all();

        $this->assertContains($perfil, $perfisDe($a['usuario']));
        $this->assertNotContains((int) $clone->id, $perfisDe($a['usuario']));
        $this->assertContains((int) $clone->id, $perfisDe($b['usuario']));
        $this->assertNotContains($perfil, $perfisDe($b['usuario']));

        $this->assertTrue($a['usuario']->fresh()->hasPermissionTo('clientes.ver'));
        $this->assertTrue($b['usuario']->fresh()->hasPermissionTo('clientes.criar'));
    }

    public function test_usuario_soft_deleted_conta_para_descobrir_a_rede(): void
    {
        $a = $this->criarRede('a');
        $extra = $this->criarUsuarioComum($a['rede'], $a['empresa']);
        $perfil = $this->criarPerfil('Antigo', null);
        $this->vincular($perfil, $extra);
        $extra->delete();

        (new RepartirPerfisPorRede)();

        $this->assertSame($a['rede']->id, $this->redeDoPerfil($perfil));
    }

    public function test_perfil_orfao_continua_sem_rede(): void
    {
        $this->garantirSeedsBase();
        $perfil = $this->criarPerfil('Orfao', null);

        (new RepartirPerfisPorRede)();

        $this->assertNull($this->redeDoPerfil($perfil));
        $this->assertSame(1, DB::table('roles')->where('name', 'Orfao')->count());
    }

    public function test_admin_continua_perfil_de_sistema_mesmo_com_varias_redes(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        (new RepartirPerfisPorRede)();

        $admins = DB::table('roles')->where('name', 'Admin')->get();
        $this->assertCount(1, $admins);
        $this->assertNull($admins->first()->rede_id);
        $this->assertSame(
            (int) $admins->first()->id,
            (int) DB::table('model_has_roles')->where('model_id', $b['usuario']->id)->value('role_id'),
        );
    }

    public function test_segunda_execucao_nao_muda_nada(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $perfil = $this->criarPerfil('Recepcao', null, ['clientes.ver']);
        $this->vincular($perfil, $a['usuario']);
        $this->vincular($perfil, $b['usuario']);
        $this->criarPerfil('Orfao', null);

        (new RepartirPerfisPorRede)();
        $perfis = DB::table('roles')->orderBy('id')->get()->toArray();
        $pivot = DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->toArray();
        $permissoes = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();

        (new RepartirPerfisPorRede)();

        $this->assertEquals($perfis, DB::table('roles')->orderBy('id')->get()->toArray());
        $this->assertEquals($pivot, DB::table('model_has_roles')->orderBy('role_id')->orderBy('model_id')->get()->toArray());
        $this->assertEquals($permissoes, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_unique_permite_mesmo_nome_em_redes_diferentes(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $this->criarPerfil('Gerente', $a['rede']->id);
        $this->criarPerfil('Gerente', $b['rede']->id);

        $this->assertSame(2, DB::table('roles')->where('name', 'Gerente')->count());
    }

    public function test_unique_recusa_duplicata_na_mesma_rede(): void
    {
        $a = $this->criarRede('a');
        $this->criarPerfil('Gerente', $a['rede']->id);

        $this->expectException(QueryException::class);
        $this->criarPerfil('Gerente', $a['rede']->id);
    }

    public function test_perfil_usado_por_tres_redes_gera_um_clone_por_rede_extra(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $c = $this->criarRede('c');
        $perfil = $this->criarPerfil('Recepcao', null, ['clientes.ver']);
        foreach ([$a, $b, $c] as $r) {
            $this->vincular($perfil, $r['usuario']);
        }

        (new RepartirPerfisPorRede)();

        $this->assertSame(3, DB::table('roles')->where('name', 'Recepcao')->count());
        foreach ([$a, $b, $c] as $r) {
            $doPerfil = DB::table('roles')->where('name', 'Recepcao')->where('rede_id', $r['rede']->id)->value('id');
            $this->assertNotNull($doPerfil);
            $vinculados = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $r['usuario']->id)
                ->where('roles.name', 'Recepcao')
                ->pluck('roles.id')->map(fn ($i) => (int) $i)->all();
            $this->assertSame([(int) $doPerfil], $vinculados);
            $this->assertSame(1, DB::table('role_has_permissions')->where('role_id', $doPerfil)->count());
        }
    }
}
