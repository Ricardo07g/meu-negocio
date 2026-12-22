<?php

declare(strict_types=1);

namespace App\Traits;

use App\Support\IdDeRota;
use Illuminate\Database\Eloquent\Model;

/**
 * Route-model binding que recusa id que nao e numero ANTES de consultar o banco.
 *
 * Sem isto, `/clientes/abc` (ou `/clientes/create` — o resource usa `novo`) virava
 * `where id = 'abc'` numa coluna bigint e o Postgres respondia SQLSTATE 22P02: erro 500 em vez de
 * "pagina nao encontrada". Devolver `null` aqui faz o Laravel lancar o mesmo
 * `ModelNotFoundException` (404) do id que nao existe — sem consulta.
 *
 * So vale quando a rota busca pela chave primaria inteira. Binding por outro campo (slug,
 * `{model:campo}`) ou model de chave texto seguem o caminho padrao do Eloquent.
 *
 * Usado pelo `BaseModel` e pelos models que nao o estendem (Usuario, PerfilAcesso, Rede, Plano).
 */
trait ResolveIdNumericoNaRota
{
    /**
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Model|null
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if (! $this->aceitaValorDeRota($value, $field)) {
            return null;
        }

        return parent::resolveRouteBinding($value, $field);
    }

    /**
     * Rota com `->withTrashed()` sobre model com SoftDeletes.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Model|null
     */
    public function resolveSoftDeletableRouteBinding($value, $field = null)
    {
        if (! $this->aceitaValorDeRota($value, $field)) {
            return null;
        }

        return parent::resolveSoftDeletableRouteBinding($value, $field);
    }

    /**
     * Binding escopado (`->scopeBindings()`, `{pai}/{filho:campo}`): quem confere o valor e o
     * model do filho, que e quem tem a chave.
     *
     * @param  string  $childType
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Model|null
     */
    public function resolveChildRouteBinding($childType, $value, $field)
    {
        $filho = $this->{$this->childRouteBindingRelationshipName($childType)}()->getRelated();

        if (in_array(ResolveIdNumericoNaRota::class, class_uses_recursive($filho), true)
            && ! $filho->aceitaValorDeRota($value, $field)) {
            return null;
        }

        return parent::resolveChildRouteBinding($childType, $value, $field);
    }

    /**
     * A rota pode buscar este valor? Falso so quando a busca e pela chave primaria inteira e o
     * valor nao e um id (`App\Support\IdDeRota`).
     */
    public function aceitaValorDeRota(mixed $valor, ?string $campo = null): bool
    {
        $campo ??= $this->getRouteKeyName();
        $buscaPelaChaveInteira = $campo === $this->getKeyName()
            && in_array($this->getKeyType(), ['int', 'integer'], true);

        return ! $buscaPelaChaveInteira || IdDeRota::aceita($valor);
    }
}
