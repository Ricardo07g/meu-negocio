<?php

declare(strict_types=1);

use App\Modules\PerfilAcesso\Support\RepartirPerfisPorRede;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Re-executavel: em producao o entrypoint roda `migrate || echo`, e DDL nao e transacional
     * no MySQL. Se uma execucao cair no meio, a proxima pula o que ja foi feito e continua
     * (o backfill e idempotente).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'rede_id')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->foreignId('rede_id')->nullable()->after('id')->constrained('redes')->cascadeOnDelete();
            });
        }

        if (Schema::hasIndex('roles', ['name', 'guard_name'], 'unique')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->dropUnique(['name', 'guard_name']);
            });
        }

        if (! Schema::hasIndex('roles', ['rede_id', 'name', 'guard_name'], 'unique')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->unique(['rede_id', 'name', 'guard_name']);
            });
        }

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

    /**
     * Volta a um perfil por (name, guard_name): o de menor id absorve usuarios e permissoes dos
     * clones. O agrupamento e do banco (GROUP BY / `=`), nao do PHP: assim segue a collation da
     * coluna — a mesma do unique (name, guard_name) recriado no down(). No MySQL
     * (utf8mb4_unicode_ci) "Recepcao" e "recepcao" colidem no indice e por isso se fundem aqui.
     */
    private function fundirClones(): void
    {
        DB::transaction(function (): void {
            $grupos = DB::table('roles')
                ->select('name', 'guard_name', DB::raw('MIN(id) as mantido'))
                ->groupBy('name', 'guard_name')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($grupos as $grupo) {
                $mantidoId = (int) $grupo->mantido;
                $clones = DB::table('roles')
                    ->where('name', $grupo->name)
                    ->where('guard_name', $grupo->guard_name)
                    ->where('id', '!=', $mantidoId)
                    ->orderBy('id')
                    ->get();

                foreach ($clones as $clone) {
                    foreach (DB::table('model_has_roles')->where('role_id', $clone->id)->get() as $vinculo) {
                        $existe = DB::table('model_has_roles')->where([
                            'role_id' => $mantidoId,
                            'model_type' => $vinculo->model_type,
                            'model_id' => $vinculo->model_id,
                        ])->exists();

                        if (! $existe) {
                            DB::table('model_has_roles')->where([
                                'role_id' => $clone->id,
                                'model_type' => $vinculo->model_type,
                                'model_id' => $vinculo->model_id,
                            ])->update(['role_id' => $mantidoId]);
                        }
                    }
                    DB::table('model_has_roles')->where('role_id', $clone->id)->delete();

                    $ja = DB::table('role_has_permissions')->where('role_id', $mantidoId)->pluck('permission_id')->all();
                    $novas = DB::table('role_has_permissions')->where('role_id', $clone->id)
                        ->whereNotIn('permission_id', $ja)->pluck('permission_id')
                        ->map(fn ($p) => ['permission_id' => $p, 'role_id' => $mantidoId])->all();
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
