<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Support;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\DB;

/**
 * Reparte os perfis de acesso (roles) globais por rede.
 *
 * Idempotente e so com query builder (sem models/escopos/eventos/cache). O perfil de
 * sistema "Admin" segue sem rede; os demais ficam com a rede dos usuarios que os usam —
 * clonando o perfil (e suas permissoes) quando usado por mais de uma rede. Perfil sem
 * usuarios continua sem rede (nao e apagado).
 */
final class RepartirPerfisPorRede
{
    public const PERFIL_DE_SISTEMA = 'Admin';

    public function __invoke(): void
    {
        DB::transaction(function (): void {
            $tipo = (new Usuario)->getMorphClass();

            $perfis = DB::table('roles')
                ->whereNull('rede_id')
                ->where('name', '!=', self::PERFIL_DE_SISTEMA)
                ->orderBy('id')
                ->get();

            foreach ($perfis as $perfil) {
                $redes = DB::table('model_has_roles')
                    ->join('usuarios', 'usuarios.id', '=', 'model_has_roles.model_id')
                    ->where('model_has_roles.role_id', $perfil->id)
                    ->where('model_has_roles.model_type', $tipo)
                    ->distinct()
                    ->orderBy('usuarios.rede_id')
                    ->pluck('usuarios.rede_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if ($redes === []) {
                    continue;
                }

                $principal = array_shift($redes);
                DB::table('roles')->where('id', $perfil->id)->update(['rede_id' => $principal]);

                foreach ($redes as $rede) {
                    $this->clonarPara($perfil, $rede, $tipo);
                }
            }
        });
    }

    private function clonarPara(object $perfil, int $rede, string $tipo): void
    {
        $cloneId = DB::table('roles')->insertGetId([
            'name' => $perfil->name,
            'guard_name' => $perfil->guard_name,
            'rede_id' => $rede,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissoes = DB::table('role_has_permissions')
            ->where('role_id', $perfil->id)
            ->pluck('permission_id')
            ->map(fn ($id) => ['permission_id' => $id, 'role_id' => $cloneId])
            ->all();

        if ($permissoes !== []) {
            DB::table('role_has_permissions')->insert($permissoes);
        }

        $usuariosDaRede = DB::table('usuarios')->where('rede_id', $rede)->select('id');

        DB::table('model_has_roles')
            ->where('role_id', $perfil->id)
            ->where('model_type', $tipo)
            ->whereIn('model_id', $usuariosDaRede)
            ->update(['role_id' => $cloneId]);
    }
}
