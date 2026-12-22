<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autorizacao de uma pessoa num navegador (ADR-0037). O navegador e identificado por um token
 * aleatorio no cookie `mn_computador`; aqui fica so o SHA-256 dele (`computador_hash`). Uma linha
 * por pedido: a situacao conta a historia (pendente -> aprovada/recusada -> encerrada).
 *
 * Hashes em `string(64)` e nao `char`: o importador do SQLite so confere `character varying`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autorizacoes_computador', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rede_id')->constrained('redes')->cascadeOnDelete();
            $table->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();

            $table->string('computador_hash', 64);
            $table->string('nome', 40)->nullable();
            $table->string('navegador', 60);

            $table->string('situacao', 20);
            $table->timestamp('pedida_em');
            $table->timestamp('decidida_em')->nullable();
            $table->foreignId('decidida_por_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->string('forma', 20)->nullable();
            $table->timestamp('expira_em')->nullable();

            $table->timestamp('encerrada_em')->nullable();
            $table->string('motivo_encerramento', 30)->nullable();
            $table->foreignId('encerrada_por_id')->nullable()->constrained('usuarios')->nullOnDelete();

            // Link de uso unico do e-mail do Admin (so o hash do token).
            $table->string('link_hash', 64)->nullable();
            $table->timestamp('link_expira_em')->nullable();

            $table->timestamps();

            $table->index(['rede_id', 'situacao'], 'autorizacoes_computador_rede_situacao_idx');
            $table->index(['usuario_id', 'computador_hash'], 'autorizacoes_computador_usuario_hash_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('autorizacoes_computador');
    }
};
