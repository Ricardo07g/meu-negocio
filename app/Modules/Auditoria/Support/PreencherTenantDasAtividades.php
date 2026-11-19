<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Preenche `rede_id` (e, quando o registro afetado diz, `empresa_id`) das linhas antigas da
 * activity_log, gravadas antes de a trilha ter tenant.
 *
 * So query builder (sem models de atividade, escopos ou eventos) e idempotente: so mexe em
 * linha com a coluna ainda nula, entao rodar de novo nao muda nada.
 *
 * Ordem da rede: o causer (quando e um Usuario — inclusive excluido) e, na falta, o registro
 * afetado: o proprio id quando ele e uma Rede, ou a coluna `rede_id` da tabela dele. A
 * empresa vem so do registro afetado (o id quando e uma Empresa, ou a coluna `empresa_id`), e
 * apenas se ele for da MESMA rede ja gravada na linha. Tipo que nao resolve para um model com
 * tabela (classe renomeada/removida, model sem rede como o Plano) fica como esta.
 */
final class PreencherTenantDasAtividades
{
    public function __invoke(): void
    {
        $conexao = DB::connection(config('activitylog.database_connection'));
        $tabela = (string) config('activitylog.table_name');

        $conexao->transaction(function () use ($conexao, $tabela): void {
            $this->redePeloCauser($conexao, $tabela);
            $this->redePeloRegistroAfetado($conexao, $tabela);
            $this->empresaPeloRegistroAfetado($conexao, $tabela);
        });
    }

    private function redePeloCauser(Connection $conexao, string $tabela): void
    {
        $conexao->table($tabela)
            ->whereNull('rede_id')
            ->where('causer_type', (new Usuario)->getMorphClass())
            ->whereNotNull('causer_id')
            ->update([
                'rede_id' => $conexao->table('usuarios')
                    ->select('usuarios.rede_id')
                    ->whereColumn('usuarios.id', "{$tabela}.causer_id"),
            ]);
    }

    private function redePeloRegistroAfetado(Connection $conexao, string $tabela): void
    {
        foreach ($this->tiposPendentes($conexao, $tabela, 'rede_id') as $tipo) {
            $alvo = $this->resolver($conexao, $tipo);

            if ($alvo === null) {
                continue;
            }

            [$classe, $tabelaAlvo, $chave] = $alvo;
            $coluna = is_a($classe, Rede::class, true) ? $chave : 'rede_id';

            if (! $conexao->getSchemaBuilder()->hasColumn($tabelaAlvo, $coluna)) {
                continue;
            }

            $conexao->table($tabela)
                ->whereNull('rede_id')
                ->where('subject_type', $tipo)
                ->whereNotNull('subject_id')
                ->update([
                    'rede_id' => $conexao->table($tabelaAlvo)
                        ->select("{$tabelaAlvo}.{$coluna}")
                        ->whereColumn("{$tabelaAlvo}.{$chave}", "{$tabela}.subject_id"),
                ]);
        }
    }

    private function empresaPeloRegistroAfetado(Connection $conexao, string $tabela): void
    {
        foreach ($this->tiposPendentes($conexao, $tabela, 'empresa_id') as $tipo) {
            $alvo = $this->resolver($conexao, $tipo);

            if ($alvo === null) {
                continue;
            }

            [$classe, $tabelaAlvo, $chave] = $alvo;
            $coluna = is_a($classe, Empresa::class, true) ? $chave : 'empresa_id';
            $schema = $conexao->getSchemaBuilder();

            if (! $schema->hasColumn($tabelaAlvo, $coluna) || ! $schema->hasColumn($tabelaAlvo, 'rede_id')) {
                continue;
            }

            $conexao->table($tabela)
                ->whereNull('empresa_id')
                ->whereNotNull('rede_id')
                ->where('subject_type', $tipo)
                ->whereNotNull('subject_id')
                ->update([
                    'empresa_id' => $conexao->table($tabelaAlvo)
                        ->select("{$tabelaAlvo}.{$coluna}")
                        ->whereColumn("{$tabelaAlvo}.{$chave}", "{$tabela}.subject_id")
                        ->whereColumn("{$tabelaAlvo}.rede_id", "{$tabela}.rede_id"),
                ]);
        }
    }

    /** @return list<string> tipos de registro afetado com linhas ainda sem a coluna */
    private function tiposPendentes(Connection $conexao, string $tabela, string $coluna): array
    {
        $consulta = $conexao->table($tabela)
            ->whereNull($coluna)
            ->whereNotNull('subject_type')
            ->whereNotNull('subject_id');

        if ($coluna === 'empresa_id') {
            $consulta->whereNotNull('rede_id');
        }

        return $consulta->distinct()->orderBy('subject_type')->pluck('subject_type')->map(fn ($t) => (string) $t)->all();
    }

    /**
     * Tipo morph -> [classe, tabela, chave] de um model existente, ou null.
     *
     * @return array{0: class-string<Model>, 1: string, 2: string}|null
     */
    private function resolver(Connection $conexao, string $tipo): ?array
    {
        $classe = Relation::getMorphedModel($tipo) ?? $tipo;

        if (! class_exists($classe) || ! is_subclass_of($classe, Model::class)) {
            return null;
        }

        /** @var Model $modelo */
        $modelo = new $classe;
        $tabelaAlvo = $modelo->getTable();

        if (! $conexao->getSchemaBuilder()->hasTable($tabelaAlvo)) {
            return null;
        }

        return [$classe, $tabelaAlvo, $modelo->getKeyName()];
    }
}
