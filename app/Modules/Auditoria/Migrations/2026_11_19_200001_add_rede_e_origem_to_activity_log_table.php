<?php

declare(strict_types=1);

use App\Modules\Auditoria\Support\PreencherTenantDasAtividades;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\{Blueprint, Builder};
use Illuminate\Support\Facades\Schema;

/**
 * Trilha de auditoria por rede: tenant (`rede_id`, `empresa_id`) e origem da acao (`ip`,
 * `navegador`, `causer_nome` como foto do nome no momento) na tabela do activitylog.
 *
 * `rede_id` e nulo de proposito: linha antiga que o backfill nao resolve (e registro sem
 * nenhum tenant) continua existindo — e invisivel para qualquer usuario logado, que so le a
 * propria rede. Rede apagada leva a trilha junto (cascade, ADR-0006); empresa apagada so
 * solta o vinculo (a trilha da rede sobrevive).
 */
return new class extends Migration
{
    /** @var list<list<string>> */
    private const INDICES = [
        ['rede_id', 'created_at'],
        ['rede_id', 'causer_id', 'created_at'],
        ['rede_id', 'empresa_id', 'created_at'],
        ['rede_id', 'batch_uuid'],
    ];

    /**
     * Re-executavel: em producao o entrypoint roda `migrate || echo`, e DDL nao e transacional
     * no MySQL. Colunas, FKs e indices tem guarda propria — uma execucao que caiu no meio e
     * retomada de onde parou; o backfill so mexe em linha ainda sem rede.
     */
    public function up(): void
    {
        $schema = $this->schema();
        $tabela = $this->tabela();

        $faltando = array_values(array_filter(
            ['rede_id', 'empresa_id', 'ip', 'navegador', 'causer_nome'],
            fn (string $coluna) => ! $schema->hasColumn($tabela, $coluna),
        ));

        if ($faltando !== []) {
            $schema->table($tabela, function (Blueprint $table) use ($faltando): void {
                if (in_array('rede_id', $faltando, true)) {
                    $table->unsignedBigInteger('rede_id')->nullable()->after('id');
                }
                if (in_array('empresa_id', $faltando, true)) {
                    $table->unsignedBigInteger('empresa_id')->nullable()->after('rede_id');
                }
                if (in_array('causer_nome', $faltando, true)) {
                    $table->string('causer_nome', 255)->nullable()->after('causer_id');
                }
                if (in_array('ip', $faltando, true)) {
                    $table->string('ip', 45)->nullable()->after('batch_uuid');
                }
                if (in_array('navegador', $faltando, true)) {
                    $table->string('navegador', 255)->nullable()->after('ip');
                }
            });
        }

        // Num Schema::table so: no SQLite cada FK nova recria a tabela inteira.
        $semRede = ! $this->temChaveEstrangeira('rede_id');
        $semEmpresa = ! $this->temChaveEstrangeira('empresa_id');

        if ($semRede || $semEmpresa) {
            $schema->table($tabela, function (Blueprint $table) use ($semRede, $semEmpresa): void {
                if ($semRede) {
                    $table->foreign('rede_id')->references('id')->on('redes')->cascadeOnDelete();
                }
                if ($semEmpresa) {
                    $table->foreign('empresa_id')->references('id')->on('empresas')->nullOnDelete();
                }
            });
        }

        foreach (self::INDICES as $colunas) {
            if (! $schema->hasIndex($tabela, $colunas)) {
                $schema->table($tabela, fn (Blueprint $table) => $table->index($colunas));
            }
        }

        (new PreencherTenantDasAtividades)();
    }

    /**
     * Ordem importa: FK antes dos indices (no MySQL a FK prende o indice que a sustenta) e
     * indices antes das colunas (no SQLite, DROP COLUMN recusa coluna indexada).
     */
    public function down(): void
    {
        $schema = $this->schema();
        $tabela = $this->tabela();

        $comRede = $this->temChaveEstrangeira('rede_id');
        $comEmpresa = $this->temChaveEstrangeira('empresa_id');

        if ($comRede || $comEmpresa) {
            $schema->table($tabela, function (Blueprint $table) use ($comRede, $comEmpresa): void {
                if ($comRede) {
                    $table->dropForeign(['rede_id']);
                }
                if ($comEmpresa) {
                    $table->dropForeign(['empresa_id']);
                }
            });
        }

        foreach (self::INDICES as $colunas) {
            if ($schema->hasIndex($tabela, $colunas)) {
                $schema->table($tabela, fn (Blueprint $table) => $table->dropIndex($colunas));
            }
        }

        $existentes = array_values(array_filter(
            ['rede_id', 'empresa_id', 'ip', 'navegador', 'causer_nome'],
            fn (string $coluna) => $schema->hasColumn($tabela, $coluna),
        ));

        if ($existentes !== []) {
            $schema->table($tabela, fn (Blueprint $table) => $table->dropColumn($existentes));
        }
    }

    private function schema(): Builder
    {
        return Schema::connection(config('activitylog.database_connection'));
    }

    private function tabela(): string
    {
        return (string) config('activitylog.table_name');
    }

    private function temChaveEstrangeira(string $coluna): bool
    {
        foreach ($this->schema()->getForeignKeys($this->tabela()) as $fk) {
            if ($fk['columns'] === [$coluna]) {
                return true;
            }
        }

        return false;
    }
};
