<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloqueio de conta por erros no codigo (spec 2026-12-20, secao 7.1): 5 erros de confirmacao
 * bloqueiam a conta por 10 minutos (`BloqueioDeConta`).
 *
 * - `bloqueado_ate`: ate quando a conta fica bloqueada (UTC); nulo ou no passado = conta livre.
 *
 * Coluna, e nao cache: o bloqueio precisa durar com o cache limpo ou o app reiniciado.
 * `timestamp` vira `timestamp without time zone` no Postgres (tipo que o importador do SQLite confere).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->timestamp('bloqueado_ate')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('bloqueado_ate');
        });
    }
};
