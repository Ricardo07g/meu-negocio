<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** As duas migrations do computador autorizado (ADR-0037) descem e sobem sem sobra. */
class ComputadorAutorizadoMigracoesTest extends TestCase
{
    use RefreshDatabase;

    public function test_tabela_de_autorizacoes_desce_e_sobe(): void
    {
        $migration = require base_path('app/Modules/Seguranca/Migrations/2026_12_22_100002_create_autorizacoes_computador_table.php');

        $this->assertTrue(Schema::hasTable('autorizacoes_computador'));

        $migration->down();

        try {
            $this->assertFalse(Schema::hasTable('autorizacoes_computador'));
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumns('autorizacoes_computador', ['rede_id', 'usuario_id', 'computador_hash', 'situacao', 'expira_em', 'link_hash']));
    }

    public function test_colunas_da_rede_descem_e_sobem(): void
    {
        $tabela = require base_path('app/Modules/Seguranca/Migrations/2026_12_22_100002_create_autorizacoes_computador_table.php');
        $colunas = require base_path('app/Modules/Tenant/Migrations/2026_12_22_100001_add_computador_autorizado_to_redes_table.php');

        // A ordem do rollback: a tabela nova sai antes das colunas da rede.
        $tabela->down();
        $colunas->down();

        try {
            $this->assertFalse(Schema::hasColumn('redes', 'computador_autorizado'));
            $this->assertFalse(Schema::hasColumn('redes', 'computador_autorizado_meses'));
        } finally {
            $colunas->up();
            $tabela->up();
        }

        $this->assertTrue(Schema::hasColumns('redes', ['computador_autorizado', 'computador_autorizado_meses']));
    }
}
