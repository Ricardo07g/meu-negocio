<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O titulo guarda o preco de tabela da venda e quem a registrou (spec 2026-12-22, secoes 7 e 12):
 * e o lugar comum aos tres tipos de venda (o servico unico nao tem model de venda), de onde a
 * listagem e o recibo tiram o desconto. `valor_tabela` nulo = venda anterior a esta regra, que
 * fica sem etiqueta de desconto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            $table->decimal('valor_tabela', 10, 2)->nullable()->after('valor_total');
            $table->foreignId('vendedor_id')->nullable()->after('valor_tabela')->constrained('usuarios')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pagamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendedor_id');
            $table->dropColumn('valor_tabela');
        });
    }
};
