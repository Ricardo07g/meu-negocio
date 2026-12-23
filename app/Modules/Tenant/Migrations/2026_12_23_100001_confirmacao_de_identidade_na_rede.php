<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Confirmacao de identidade escolhida pela rede (ADR-0038). O "2FA para exportar" vira o item
 * "Confirmacao de identidade": a chave do item vira `confirmacao_ligada`, o modo da exportacao
 * `confirmacao_exportacao_modo`, e entram as partes, o metodo e a validade do codigo.
 *
 * Quem exigia 2FA para exportar continua igual: ligado, so a parte Exportacoes, so o codigo. As
 * demais redes ficam desligadas, com os padroes de quando o Admin ligar pela primeira vez.
 */
return new class extends Migration
{
    private const NOVAS = [
        'confirmacao_exportacoes', 'confirmacao_contas_admin', 'confirmacao_usuarios', 'confirmacao_perfis',
        'confirmacao_metodo', 'confirmacao_minutos',
    ];

    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->renameColumn('exigir_2fa_exportar', 'confirmacao_ligada');
            $table->renameColumn('exigir_2fa_exportar_modo', 'confirmacao_exportacao_modo');
        });

        Schema::table('redes', function (Blueprint $table) {
            $table->boolean('confirmacao_exportacoes')->default(true);
            $table->boolean('confirmacao_contas_admin')->default(true);
            $table->boolean('confirmacao_usuarios')->default(false);
            $table->boolean('confirmacao_perfis')->default(false);
            $table->string('confirmacao_metodo', 20)->default('senha_ou_codigo');
            $table->smallInteger('confirmacao_minutos')->default(15);
        });

        DB::table('redes')->where('confirmacao_ligada', true)->update([
            'confirmacao_metodo' => 'so_codigo',
            'confirmacao_contas_admin' => false,
        ]);

        // O item antigo guardava o modo ao desligar. Desligada, a rede fica com "senha ou codigo",
        // que nao tem "um codigo a cada arquivo": volta para a janela, e so liga quem escolher.
        DB::table('redes')->where('confirmacao_ligada', false)->update(['confirmacao_exportacao_modo' => 'janela']);
    }

    /** Volta ao "2FA para exportar": item ligado = exigencia ligada (o metodo escolhido se perde). */
    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn(self::NOVAS);
        });

        Schema::table('redes', function (Blueprint $table) {
            $table->renameColumn('confirmacao_ligada', 'exigir_2fa_exportar');
            $table->renameColumn('confirmacao_exportacao_modo', 'exigir_2fa_exportar_modo');
        });
    }
};
