<?php

declare(strict_types=1);

namespace Tests\Feature\Pagamento;

use App\Modules\Pagamento\Models\ParcelaPagamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use Database\Factories\{PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * A tela de baixa de parcela a receber (GET parcelas-pagamento/{parcela}/baixa) exige a mesma
 * permissao do POST que ela envia: `pagamento.editar` (SalvarBaixaParcelaRequest).
 */
class BaixaParcelaFormPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    /** @param array{rede: Rede, empresa: Empresa} $contexto */
    private function criarParcela(array $contexto): ParcelaPagamento
    {
        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'valor_total' => 150.00,
        ]);

        return ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 150.00,
        ]);
    }

    public function test_tela_de_baixa_abre_para_quem_pode_dar_baixa(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['pagamento.ver', 'pagamento.editar']);

        $this->get(route('parcelas-pagamento.baixa-form', $parcela))
            ->assertOk()
            ->assertSee(route('parcelas-pagamento.baixa', $parcela), false);
    }

    public function test_tela_de_baixa_e_negada_a_quem_so_ve_pagamentos(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['pagamento.ver']);

        $this->get(route('parcelas-pagamento.baixa-form', $parcela))->assertForbidden();
    }

    public function test_permissao_de_baixar_despesa_nao_abre_a_baixa_de_recebimento(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['pagamento.ver', 'despesa.editar']);

        $this->get(route('parcelas-pagamento.baixa-form', $parcela))->assertForbidden();
    }
}
