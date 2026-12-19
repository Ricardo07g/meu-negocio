<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Scopes;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\{Builder, Model, Scope};

/**
 * Leitura da trilha restrita a rede de quem esta logado.
 *
 * Mesmo comportamento do RedeTrait, sem usar o trait (o `creating` dele preencheria a rede
 * pelo usuario logado ANTES do registro afetado, invertendo a ordem da Atividade):
 *  - logado: so a propria rede — linha sem rede nao aparece para ninguem;
 *  - logado sem rede (nao deveria existir): fecha em vez de abrir;
 *  - sem usuario (console, fila, poda por retencao): nao filtra.
 */
final class AtividadeDaRedeScope implements Scope
{
    private static bool $resolvendo = false;

    public function apply(Builder $builder, Model $model): void
    {
        $usuario = self::usuarioLogado();

        if ($usuario === null) {
            return;
        }

        $redeId = self::redeDe($usuario);

        if ($redeId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->getTable().'.rede_id', $redeId);
    }

    /** Rede de quem esta logado, ou null (sem login, ou logado sem rede). */
    public static function redeDoUsuarioLogado(): ?int
    {
        return self::redeDe(self::usuarioLogado());
    }

    private static function redeDe(?Authenticatable $usuario): ?int
    {
        if (! $usuario instanceof Usuario || ! $usuario->rede_id) {
            return null;
        }

        return (int) $usuario->rede_id;
    }

    /** Mesma protecao do RedeTrait contra recursao enquanto o guard resolve o usuario. */
    private static function usuarioLogado(): ?Authenticatable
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
