<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Scopes;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\{Builder, Model, Scope};

/**
 * Perfis visiveis a quem esta logado: os da propria rede + o Admin de sistema
 * (rede_id nulo). Perfil sem rede com outro nome nao aparece para ninguem logado.
 *
 * Sem usuario autenticado (console, fila, registro, seeders) nao filtra — mesmo
 * comportamento do RedeTrait. Colunas qualificadas: o escopo tambem roda dentro dos
 * joins/whereHas do Spatie (ex.: Usuario::roles()).
 */
final class PerfilDaRedeScope implements Scope
{
    private static bool $resolvendo = false;

    public function apply(Builder $builder, Model $model): void
    {
        $usuario = self::usuarioAutenticado();

        if ($usuario === null) {
            return;
        }

        // Logado sem rede (nao deveria existir): fecha em vez de abrir — so o Admin de sistema.
        $redeId = self::redeDe($usuario);
        $tabela = $model->getTable();

        $builder->where(function (Builder $visiveis) use ($tabela, $redeId): void {
            if ($redeId !== null) {
                $visiveis->where("{$tabela}.rede_id", $redeId);
            }

            $visiveis->orWhere(fn (Builder $sistema) => $sistema
                ->whereNull("{$tabela}.rede_id")
                ->where("{$tabela}.name", PerfilAcesso::ADMIN));
        });
    }

    /** Rede de quem esta logado, ou null sem usuario autenticado. */
    public static function redeDoUsuarioLogado(): ?int
    {
        return self::redeDe(self::usuarioAutenticado());
    }

    /** Ha alguem logado? (a rede dele pode ser nula: usuario sem rede ou nao-Usuario). */
    public static function haUsuarioLogado(): bool
    {
        return self::usuarioAutenticado() !== null;
    }

    private static function redeDe(?Authenticatable $usuario): ?int
    {
        if (! $usuario instanceof Usuario || ! $usuario->rede_id) {
            return null;
        }

        return (int) $usuario->rede_id;
    }

    /** Mesma protecao do RedeTrait contra recursao enquanto o guard resolve o usuario. */
    private static function usuarioAutenticado(): ?Authenticatable
    {
        if (self::$resolvendo) {
            return null;
        }

        self::$resolvendo = true;

        try {
            return auth()->user();
        } finally {
            self::$resolvendo = false;
        }
    }
}
