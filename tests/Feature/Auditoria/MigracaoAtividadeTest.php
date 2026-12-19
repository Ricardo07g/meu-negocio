<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * down() e re-execucao do up() da migration que poe o tenant na activity_log. Usa
 * DatabaseMigrations (sem a transacao do RefreshDatabase): no SQLite, mexer em FK recria a
 * tabela, e o PRAGMA de FK so vale fora de transacao.
 */
class MigracaoAtividadeTest extends TestCase
{
    use CriaTenant;
    use DatabaseMigrations;

    private const COLUNAS = ['rede_id', 'empresa_id', 'ip', 'navegador', 'causer_nome'];

    private const INDICES = [
        ['rede_id', 'created_at'],
        ['rede_id', 'causer_id', 'created_at'],
        ['rede_id', 'empresa_id', 'created_at'],
        ['rede_id', 'batch_uuid'],
    ];

    private function migration(): object
    {
        return require base_path('app/Modules/Auditoria/Migrations/2026_11_19_200001_add_rede_e_origem_to_activity_log_table.php');
    }

    private function linhaSemRede(int $causerId): int
    {
        return DB::table('activity_log')->insertGetId([
            'log_name' => 'default',
            'description' => 'linha antiga',
            'causer_type' => (new Usuario)->getMorphClass(),
            'causer_id' => $causerId,
            'properties' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, string> coluna => on_delete */
    private function chavesEstrangeiras(): array
    {
        return collect(Schema::getForeignKeys('activity_log'))
            ->mapWithKeys(fn (array $fk) => [implode(',', $fk['columns']) => strtolower((string) $fk['on_delete'])])
            ->all();
    }

    private function assertMigracaoCompleta(): void
    {
        foreach (self::COLUNAS as $coluna) {
            $this->assertTrue(Schema::hasColumn('activity_log', $coluna), $coluna);
        }
        foreach (self::INDICES as $indice) {
            $this->assertTrue(Schema::hasIndex('activity_log', $indice), implode(',', $indice));
        }

        $fks = $this->chavesEstrangeiras();
        $this->assertSame('cascade', $fks['rede_id'] ?? null);
        $this->assertSame('set null', $fks['empresa_id'] ?? null);
    }

    /** Em producao o entrypoint roda `migrate || echo`: um up() que caiu no meio precisa poder rodar de novo. */
    public function test_up_roda_de_novo_sobre_a_migracao_ja_aplicada(): void
    {
        $a = $this->criarRede('a');
        $linha = $this->linhaSemRede($a['usuario']->id);

        $this->migration()->up();

        $this->assertMigracaoCompleta();
        $this->assertSame($a['rede']->id, (int) DB::table('activity_log')->where('id', $linha)->value('rede_id'));
    }

    public function test_up_retoma_migracao_interrompida_depois_de_criar_as_colunas(): void
    {
        $migration = $this->migration();
        $migration->down();

        // Estado de um up() que caiu logo apos adicionar as colunas (sem FKs nem indices).
        Schema::table('activity_log', function (Blueprint $table): void {
            $table->unsignedBigInteger('rede_id')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('navegador', 255)->nullable();
            $table->string('causer_nome', 255)->nullable();
        });

        $migration->up();

        $this->assertMigracaoCompleta();
    }

    public function test_down_remove_tudo_preservando_as_linhas_e_up_restaura(): void
    {
        $a = $this->criarRede('a');
        $linha = $this->linhaSemRede($a['usuario']->id);
        $migration = $this->migration();

        $migration->down();

        try {
            foreach (self::COLUNAS as $coluna) {
                $this->assertFalse(Schema::hasColumn('activity_log', $coluna), $coluna);
            }
            $this->assertSame([], $this->chavesEstrangeiras());
            $this->assertTrue(DB::table('activity_log')->where('id', $linha)->exists());
        } finally {
            $migration->up();
        }

        $this->assertMigracaoCompleta();
        $this->assertSame($a['rede']->id, (int) DB::table('activity_log')->where('id', $linha)->value('rede_id'));
    }
}
