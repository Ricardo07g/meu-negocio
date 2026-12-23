<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Limite de desconto por perfil, em % (spec 2026-12-22, secao 9). Todo perfil nasce com 0 —
 * os que ja existem tambem: a partir do deploy, desconto de quem nao e Admin passa a ser
 * conferido, ate o Admin configurar os perfis. O Admin de sistema ignora a coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->decimal('limite_desconto', 5, 2)->default(0)->after('rede_id');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('limite_desconto');
        });
    }
};
