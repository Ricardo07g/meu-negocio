<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Politica da rede: ligado pelo Admin, exportar (extrato e auditoria) exige o codigo do
 * aplicativo autenticador — a senha deixa de bastar. Desligado = confirmacao por codigo ou senha.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->boolean('exigir_2fa_exportar')->default(false)->after('exigir_2fa');
        });
    }

    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn('exigir_2fa_exportar');
        });
    }
};
