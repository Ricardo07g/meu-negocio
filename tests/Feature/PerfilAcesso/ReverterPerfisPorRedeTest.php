<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Support\RepartirPerfisPorRede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * down() da migration de rede_id em roles. Usa DatabaseMigrations (sem a transacao do
 * RefreshDatabase) porque o SQLite recria a tabela ao alterar `roles` e so respeita o
 * PRAGMA de FK fora de transacao.
 */
class ReverterPerfisPorRedeTest extends TestCase
{
    use CriaTenant;
    use DatabaseMigrations;

    private function inserirPerfil(string $nome): int
    {
        return DB::table('roles')->insertGetId(['name' => $nome, 'guard_name' => 'web', 'rede_id' => null, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_down_funde_clones_e_up_reparte_de_novo(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $perfil = $this->inserirPerfil('Recepcao');
        $ver = DB::table('permissions')->insertGetId(['name' => 'clientes.ver', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_has_permissions')->insert(['permission_id' => $ver, 'role_id' => $perfil]);
        foreach ([$a, $b] as $r) {
            DB::table('model_has_roles')->insert(['role_id' => $perfil, 'model_type' => (new Usuario)->getMorphClass(), 'model_id' => $r['usuario']->id]);
        }
        (new RepartirPerfisPorRede)();

        // Permissao extra so no clone: a uniao precisa preserva-la.
        $clone = (int) DB::table('roles')->where('name', 'Recepcao')->where('rede_id', $b['rede']->id)->value('id');
        $extra = DB::table('permissions')->insertGetId(['name' => 'clientes.excluir', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_has_permissions')->insert(['permission_id' => $extra, 'role_id' => $clone]);

        $migration = require base_path('app/Modules/PerfilAcesso/Migrations/2026_11_19_100001_add_rede_id_to_roles_table.php');

        $migration->down();

        try {
            $this->assertFalse(Schema::hasColumn('roles', 'rede_id'));
            $this->assertSame(1, DB::table('roles')->where('name', 'Recepcao')->count());
            $this->assertSame(1, DB::table('roles')->where('name', 'Admin')->count());
            $this->assertSame($perfil, (int) DB::table('roles')->where('name', 'Recepcao')->value('id'));

            $tipo = (new Usuario)->getMorphClass();
            foreach ([$a, $b] as $r) {
                $this->assertSame(1, DB::table('model_has_roles')
                    ->where('role_id', $perfil)->where('model_type', $tipo)->where('model_id', $r['usuario']->id)->count());
            }
            $this->assertSame(0, DB::table('model_has_roles')->where('role_id', $clone)->count());
            $this->assertEqualsCanonicalizing(
                [(int) DB::table('permissions')->where('name', 'clientes.ver')->value('id'), (int) $extra],
                DB::table('role_has_permissions')->where('role_id', $perfil)->pluck('permission_id')->map(fn ($i) => (int) $i)->all(),
            );
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('roles', 'rede_id'));
        $this->assertSame(2, DB::table('roles')->where('name', 'Recepcao')->count());
    }
}
