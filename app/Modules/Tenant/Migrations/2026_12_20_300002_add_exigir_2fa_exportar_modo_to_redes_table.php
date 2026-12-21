<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Como o codigo do app e pedido para exportar quando a rede exige a verificacao: `janela` (uma
 * vez a cada 15 minutos, o comportamento de hoje) ou `cada_download`. So vale com
 * `exigir_2fa_exportar` ligado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->string('exigir_2fa_exportar_modo', 20)->default('janela')->after('exigir_2fa_exportar');
        });
    }

    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn('exigir_2fa_exportar_modo');
        });
    }
};
