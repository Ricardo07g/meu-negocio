<?php

declare(strict_types=1);

namespace App\Support\Banco\Console;

use App\Support\Banco\ImportadorDoSqlite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * A troca do SQLite pelo Postgres em producao (ADR-0027, Etapa 1): o entrypoint roda
 * este comando entre o `migrate` e o `db:seed` quando `DB_CONNECTION=pgsql` e
 * `DB_IMPORT_SQLITE` aponta para o arquivo antigo. O ensaio usa o mesmo comando.
 *
 * Mora junto do importador, como os comandos dos modulos moram junto do modulo: nao
 * e de nenhum modulo de negocio.
 */
class ImportarSqlite extends Command
{
    protected $signature = 'banco:importar-sqlite
                            {arquivo : O arquivo SQLite de origem}
                            {--pular=* : Tabelas a deixar de fora; substitui o padrao (cache, cache_locks, sessions, jobs, failed_jobs, job_batches). migrations sai sempre}';

    protected $description = 'Copia os dados de um SQLite para o banco padrao (Postgres), com as mesmas migrations rodadas';

    private const ORIGEM = 'importacao_sqlite';

    public function handle(): int
    {
        $arquivo = (string) $this->argument('arquivo');

        if (! is_file($arquivo) || ! is_readable($arquivo)) {
            $this->error("Arquivo SQLite não encontrado: {$arquivo}");

            return self::FAILURE;
        }

        config(['database.connections.'.self::ORIGEM => [
            'driver' => 'sqlite',
            'database' => $arquivo,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        /** @var list<string> $pular */
        $pular = array_values($this->option('pular') ?: ImportadorDoSqlite::PULAR_POR_PADRAO);

        try {
            $contagens = (new ImportadorDoSqlite(DB::connection(self::ORIGEM), DB::connection()))->importar($pular);
        } catch (Throwable $e) {
            // A mensagem do importador diz tabela, id e coluna — nunca o conteudo da linha.
            $this->error('Importação cancelada: nada foi gravado no Postgres.');
            $this->line($e->getMessage());

            return self::FAILURE;
        } finally {
            DB::purge(self::ORIGEM);
        }

        if ($contagens === null) {
            $this->warn('O Postgres já tem redes ou usuários: nada foi importado.');

            return self::SUCCESS;
        }

        // Os papeis e permissoes agora sao os da origem, com os ids dela.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->table(['Tabela', 'Linhas'], collect($contagens)->map(fn (int $linhas, string $tabela) => [$tabela, $linhas])->values()->all());
        $this->info(sprintf('Importadas %d linhas de %d tabelas.', array_sum($contagens), count($contagens)));

        return self::SUCCESS;
    }
}
