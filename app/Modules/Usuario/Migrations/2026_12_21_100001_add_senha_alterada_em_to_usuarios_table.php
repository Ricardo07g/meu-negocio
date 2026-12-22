<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando a senha foi gravada pela ultima vez (o model preenche ao salvar uma senha nova). E a
 * referencia da troca de senha periodica e do pedido de troca do Admin. Sem backfill: nulo vale
 * como "antes de qualquer pedido" e, na periodica, o prazo conta da ativacao do item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->timestamp('senha_alterada_em')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('senha_alterada_em');
        });
    }
};
