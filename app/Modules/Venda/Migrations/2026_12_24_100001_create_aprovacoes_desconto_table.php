<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Pedido de aprovacao de desconto a distancia (ADR-0040): quem pediu, por que, a foto da venda e a
 * impressao digital dela. `pagamento_id` e a venda que usou a aprovacao (o titulo e o ponto comum dos
 * tres tipos de venda). `formulario` so existe enquanto o pedido vive: serve para devolver a tela
 * preenchida ao vendedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aprovacoes_desconto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rede_id')->constrained('redes')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            // Sem cascata (ADR-0006): o historico do desconto nao some junto com a pessoa.
            $table->foreignId('solicitante_id')->constrained('usuarios');
            $table->foreignId('aprovador_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->foreignId('pagamento_id')->nullable()->unique()->constrained('pagamentos')->nullOnDelete();

            $table->string('tipo', 20);
            $table->json('foto');
            $table->string('impressao', 64);
            $table->json('formulario')->nullable();

            $table->decimal('valor_tabela', 10, 2);
            $table->decimal('valor_cobrado', 10, 2);
            $table->decimal('percentual', 5, 2);
            $table->decimal('limite_solicitante', 5, 2);

            $table->string('motivo', 300);
            $table->string('motivo_recusa', 300)->nullable();

            $table->string('situacao', 20);
            $table->timestamp('pedido_em');
            $table->timestamp('expira_em');
            $table->timestamp('decidido_em')->nullable();
            $table->timestamp('usado_em')->nullable();

            $table->timestamps();

            $table->index(['rede_id', 'empresa_id'], 'aprovacoes_desconto_rede_empresa_idx');
            $table->index(['rede_id', 'situacao', 'expira_em'], 'aprovacoes_desconto_rede_situacao_idx');
        });

        // Um pedido vivo por vendedor, garantido pelo banco (o Blueprint nao tem indice parcial).
        DB::statement("create unique index aprovacoes_desconto_viva_unica on aprovacoes_desconto (solicitante_id) where situacao in ('pendente', 'aprovado')");
    }

    public function down(): void
    {
        Schema::dropIfExists('aprovacoes_desconto');
    }
};
