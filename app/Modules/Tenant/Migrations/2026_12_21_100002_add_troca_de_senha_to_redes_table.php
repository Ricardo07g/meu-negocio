<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Troca de senha da rede (Seguranca > Configuracoes):
 * - `troca_senha_periodica` + `troca_senha_dias`: o item e o periodo (o periodo sobrevive a desligar);
 * - `troca_senha_desde`: ligar ou mudar o periodo da a todos o prazo inteiro a partir dali;
 * - `troca_senha_pedida_em` + `troca_senha_vale_a_partir`: o pedido do Admin a toda a equipe
 *   (quem tem a senha de antes do pedido troca a partir do momento em que ele vale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->boolean('troca_senha_periodica')->default(false)->after('exigir_2fa_exportar_modo');
            $table->smallInteger('troca_senha_dias')->default(45)->after('troca_senha_periodica');
            $table->timestamp('troca_senha_desde')->nullable()->after('troca_senha_dias');
            $table->timestamp('troca_senha_pedida_em')->nullable()->after('troca_senha_desde');
            $table->timestamp('troca_senha_vale_a_partir')->nullable()->after('troca_senha_pedida_em');
        });
    }

    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn([
                'troca_senha_periodica',
                'troca_senha_dias',
                'troca_senha_desde',
                'troca_senha_pedida_em',
                'troca_senha_vale_a_partir',
            ]);
        });
    }
};
