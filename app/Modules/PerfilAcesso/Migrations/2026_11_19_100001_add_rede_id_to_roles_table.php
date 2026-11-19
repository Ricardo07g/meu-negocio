<?php

declare(strict_types=1);

use App\Modules\PerfilAcesso\Support\RepartirPerfisPorRede;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->foreignId('rede_id')->nullable()->after('id')->constrained('redes')->cascadeOnDelete();
        });

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique(['name', 'guard_name']);
            $table->unique(['rede_id', 'name', 'guard_name']);
        });

        (new RepartirPerfisPorRede)();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $this->fundirClones();

        // Sem checagem de FK: no SQLite, alterar `roles` recria a tabela e cascatearia o pivot.
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('roles', function (Blueprint $table): void {
                $table->dropForeign(['rede_id']);
            });

            Schema::table('roles', function (Blueprint $table): void {
                $table->dropUnique(['rede_id', 'name', 'guard_name']);
            });

            Schema::table('roles', function (Blueprint $table): void {
                $table->dropColumn('rede_id');
                $table->unique(['name', 'guard_name']);
            });
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Volta a um perfil por (name, guard_name): o de menor id absorve usuarios e permissoes dos clones. */
    private function fundirClones(): void
    {
        DB::transaction(function (): void {
            $grupos = DB::table('roles')->orderBy('id')->get()->groupBy(fn ($r) => $r->name."\0".$r->guard_name);

            foreach ($grupos as $perfis) {
                $mantido = $perfis->first();

                foreach ($perfis->skip(1) as $clone) {
                    foreach (DB::table('model_has_roles')->where('role_id', $clone->id)->get() as $vinculo) {
                        $existe = DB::table('model_has_roles')->where([
                            'role_id' => $mantido->id,
                            'model_type' => $vinculo->model_type,
                            'model_id' => $vinculo->model_id,
                        ])->exists();

                        if (! $existe) {
                            DB::table('model_has_roles')->where([
                                'role_id' => $clone->id,
                                'model_type' => $vinculo->model_type,
                                'model_id' => $vinculo->model_id,
                            ])->update(['role_id' => $mantido->id]);
                        }
                    }
                    DB::table('model_has_roles')->where('role_id', $clone->id)->delete();

                    $ja = DB::table('role_has_permissions')->where('role_id', $mantido->id)->pluck('permission_id')->all();
                    $novas = DB::table('role_has_permissions')->where('role_id', $clone->id)
                        ->whereNotIn('permission_id', $ja)->pluck('permission_id')
                        ->map(fn ($p) => ['permission_id' => $p, 'role_id' => $mantido->id])->all();
                    if ($novas !== []) {
                        DB::table('role_has_permissions')->insert($novas);
                    }
                    DB::table('role_has_permissions')->where('role_id', $clone->id)->delete();

                    DB::table('roles')->where('id', $clone->id)->delete();
                }
            }
        });
    }
};
