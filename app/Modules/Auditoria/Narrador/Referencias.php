<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use App\Modules\Tenant\Models\Rede;
use Illuminate\Database\Eloquent\Model;

/**
 * Registros citados pelas atividades de uma pagina, buscados EM LOTE: uma consulta por tipo,
 * so com os ids que ainda faltam.
 *
 * Nunca pelo `subject()` vivo: sem os escopos globais (o SoftDeletes esconderia quem foi
 * excluido; o da empresa, o que e de outra unidade; sem login o da rede nao filtra) e com a
 * rede SEMPRE explicita — um id de outra rede gravado na trilha simplesmente nao e achado e
 * vira "#id". Sem os escopos o SoftDeletes tambem sai: excluidos sao achados (withTrashed).
 */
final class Referencias
{
    /** @var array<class-string<Model>, array<int, array<string, mixed>|null>> null = procurado e nao achado */
    private array $registros = [];

    /** @param \Closure(class-string<Model>): Descritor $descritorDe */
    public function __construct(
        private readonly int $redeId,
        private readonly \Closure $descritorDe,
    ) {}

    /** @param array<class-string<Model>, array<int|string, int>> $pedidos tipo => ids */
    public function carregar(array $pedidos): void
    {
        foreach ($pedidos as $classe => $ids) {
            $faltam = array_values(array_diff(array_unique($ids), array_keys($this->registros[$classe] ?? [])));
            $descritor = ($this->descritorDe)($classe);
            $colunas = $descritor->colunas();

            if ($faltam === [] || $colunas === [] || ! is_subclass_of($classe, Model::class)) {
                continue;
            }

            /** @var Model $modelo */
            $modelo = new $classe;
            $chave = $modelo->getKeyName();
            $consulta = $classe::withoutGlobalScopes()->whereIn($chave, $faltam);
            $consulta = match (true) {
                $modelo instanceof Rede => $consulta->whereKey($this->redeId),
                $descritor->global() => $consulta,
                default => $consulta->where('rede_id', $this->redeId),
            };

            foreach ($faltam as $id) {
                $this->registros[$classe][$id] = null;
            }

            // Query builder: so as colunas pedidas (nada de segredo do Usuario na memoria) e
            // sem casts/acessores — o Formatador le os valores crus.
            foreach ($consulta->toBase()->get([$chave, ...$colunas]) as $linha) {
                $this->registros[$classe][(int) $linha->{$chave}] = (array) $linha;
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function registro(string $classe, int $id): ?array
    {
        return $this->registros[$classe][$id] ?? null;
    }

    /** Nome do registro (pela coluna de nome do descritor), ou null se nao for da rede. */
    public function nome(string $classe, int $id): ?string
    {
        $campo = ($this->descritorDe)($classe)->campoNome();
        $valor = $campo !== null ? ($this->registro($classe, $id)[$campo] ?? null) : null;

        return is_scalar($valor) && (string) $valor !== '' ? (string) $valor : null;
    }
}
