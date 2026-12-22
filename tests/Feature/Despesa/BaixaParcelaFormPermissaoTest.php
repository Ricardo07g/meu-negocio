<?php

declare(strict_types=1);

namespace Tests\Feature\Despesa;

use App\Modules\Despesa\Models\ParcelaDespesa;
use App\Modules\Tenant\Models\{Empresa, Rede};
use Database\Factories\{DespesaFactory, ParcelaDespesaFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * A tela de baixa de parcela a pagar (GET parcelas-despesa/{parcela}/baixa) exige a mesma
 * permissao do POST que ela envia: `despesa.editar` (SalvarBaixaParcelaRequest).
 */
class BaixaParcelaFormPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    /** @param array{rede: Rede, empresa: Empresa} $contexto */
    private function criarParcela(array $contexto): ParcelaDespesa
    {
        $despesa = DespesaFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'valor_total' => 90.00,
        ]);

        return ParcelaDespesaFactory::new()->pendente()->create([
            'despesa_id' => $despesa->id,
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'numero' => 1,
            'total' => 1,
            'valor' => 90.00,
        ]);
    }

    public function test_tela_de_baixa_abre_para_quem_pode_pagar_despesa(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['despesa.ver', 'despesa.editar']);

        $this->get(route('parcelas-despesa.baixa-form', $parcela))
            ->assertOk()
            ->assertSee(route('parcelas-despesa.baixa', $parcela), false);
    }

    public function test_tela_de_baixa_e_negada_a_quem_so_ve_despesas(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['despesa.ver']);

        $this->get(route('parcelas-despesa.baixa-form', $parcela))->assertForbidden();
    }

    public function test_permissao_de_receber_nao_abre_a_baixa_de_despesa(): void
    {
        $contexto = $this->criarRede();
        $parcela = $this->criarParcela($contexto);
        $this->entrarComPermissoes($contexto, ['despesa.ver', 'pagamento.editar']);

        $this->get(route('parcelas-despesa.baixa-form', $parcela))->assertForbidden();
    }
}
