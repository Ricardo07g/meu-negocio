<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Computador autorizado (Seguranca > Configuracoes, ADR-0035): a chave do item e o prazo de cada
 * autorizacao em meses (1, 3, 6 ou 12). O prazo sobrevive a desligar e ligar o item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->boolean('computador_autorizado')->default(false)->after('troca_senha_vale_a_partir');
            $table->smallInteger('computador_autorizado_meses')->default(3)->after('computador_autorizado');
        });
    }

    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn(['computador_autorizado', 'computador_autorizado_meses']);
        });
    }
};
