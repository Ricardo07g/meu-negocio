<?php

declare(strict_types=1);

namespace App\Support\Banco\Console;

use App\Support\Banco\{ImportacaoRecusada, ImportadorDoSqlite};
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

    /**
     * So a mensagem do proprio importador sai: ela diz tabela, id e coluna, nunca o conteudo
     * da linha. Qualquer outra excecao — as do banco trazem o SQL com os valores — vira so a
     * classe.
     */
    private function cancelar(Throwable $e): int
    {
        $this->error('Importação cancelada: nada foi gravado no Postgres.');
        $this->line($e instanceof ImportacaoRecusada ? $e->getMessage() : 'Erro inesperado ('.class_basename($e).').');

        return self::FAILURE;
    }

    public function handle(): int
    {
        $arquivo = (string) $this->argument('arquivo');

        // Primeiro o destino, depois o arquivo: com o Postgres ja em uso (a troca foi
        // feita), o arquivo antigo pode nem existir mais, e o deploy nao pode cair por isso.
        try {
            if (ImportadorDoSqlite::destinoEmUso(DB::connection())) {
                return $this->nadaImportado();
            }
        } catch (Throwable $e) {
            return $this->cancelar($e);
        }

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
            return $this->cancelar($e);
        } finally {
            DB::purge(self::ORIGEM);
        }

        if ($contagens === null) {
            return $this->nadaImportado();
        }

        // Os papeis e permissoes agora sao os da origem, com os ids dela.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->table(['Tabela', 'Linhas'], collect($contagens)->map(fn (int $linhas, string $tabela) => [$tabela, $linhas])->values()->all());
        $this->info(sprintf('Importadas %d linhas de %d tabelas.', array_sum($contagens), count($contagens)));

        return self::SUCCESS;
    }

    private function nadaImportado(): int
    {
        $this->warn('O Postgres já tem redes ou usuários: nada foi importado.');

        return self::SUCCESS;
    }
}
