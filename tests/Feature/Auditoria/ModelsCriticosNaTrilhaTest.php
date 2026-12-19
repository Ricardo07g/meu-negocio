<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{CondicaoPagamento, StatusDespesa, StatusVendaProduto, TipoMovimentoEstoque};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Despesa\Models\Despesa;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Produto\Models\Produto;
use App\Modules\Venda\Models\VendaProduto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke test da trilha (FECH-013): criar um registro nos models criticos transacionais grava
 * uma linha na activity_log, lida pelo model Atividade (o da rede de quem esta logado). Sem
 * esta verificacao o trait pode estar aplicado mas desligado por config
 * (`activitylog.enabled = false`) sem ninguem notar.
 */
class ModelsCriticosNaTrilhaTest extends TestCase
{
    use RefreshDatabase;

    public function test_models_criticos_geram_log_de_atividade(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $produto = Produto::create([
            'rede_id' => $contexto['rede']->id,
            'nome' => 'Item para auditoria',
            'valor_venda' => 30.00,
            'valor_custo' => 15.00,
            'quantidade' => 5,
            'ativo' => true,
        ]);

        // 1) Despesa
        $logsAntes = Atividade::count();
        $despesa = Despesa::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'nome' => 'Conta de luz',
            'valor_total' => 150.00,
            'condicao_pagamento' => CondicaoPagamento::AVista,
            'mes_referencia' => now()->startOfMonth(),
            'data_emissao' => now()->toDateString(),
            'status' => StatusDespesa::Pendente,
        ]);
        $this->assertGreaterThan($logsAntes, Atividade::count(), 'Criar Despesa deveria gerar log.');
        $this->assertTrue(
            Atividade::where('subject_type', Despesa::class)
                ->where('subject_id', $despesa->id)
                ->exists(),
            'Activity log deveria ter entrada apontando para a Despesa criada.'
        );

        // 2) VendaProduto
        $venda = VendaProduto::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'data' => now()->toDateString(),
            'subtotal' => 30.00,
            'valor_total' => 30.00,
            'status' => StatusVendaProduto::Ativa,
        ]);
        $this->assertTrue(
            Atividade::where('subject_type', VendaProduto::class)
                ->where('subject_id', $venda->id)
                ->exists(),
            'Activity log deveria ter entrada apontando para a VendaProduto criada.'
        );

        // 3) MovimentoEstoque
        $movimento = MovimentoEstoque::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'produto_id' => $produto->id,
            'tipo' => TipoMovimentoEstoque::Entrada,
            'quantidade' => 3,
        ]);
        $this->assertTrue(
            Atividade::where('subject_type', MovimentoEstoque::class)
                ->where('subject_id', $movimento->id)
                ->exists(),
            'Activity log deveria ter entrada apontando para o MovimentoEstoque criado.'
        );
    }
}
