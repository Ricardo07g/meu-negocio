<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspensao de conta pela resposta ao GuardaBot (parte 2, fase B).
 *
 * - `suspenso_em`: quando a conta foi suspensa; nulo = conta normal.
 * - `motivo_suspensao`: codigo curto interno (nunca mostrado ao suspenso).
 *
 * Diferente de `ativo` (decisao administrativa), a suspensao e automatica e reversivel
 * pelo Admin da rede.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->timestamp('suspenso_em')->nullable();
            $table->string('motivo_suspensao', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn(['suspenso_em', 'motivo_suspensao']);
        });
    }
};
