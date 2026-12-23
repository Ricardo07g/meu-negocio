<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Parte "Aprovacao de desconto" da Confirmacao de identidade (ADR-0040): nasce desmarcada em toda rede. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->boolean('confirmacao_descontos')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('redes', function (Blueprint $table) {
            $table->dropColumn('confirmacao_descontos');
        });
    }
};
