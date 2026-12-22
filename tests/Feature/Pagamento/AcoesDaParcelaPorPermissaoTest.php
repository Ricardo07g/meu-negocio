<?php

declare(strict_types=1);

namespace Tests\Feature\Pagamento;

use App\Enums\CondicaoPagamento;
use App\Modules\Pagamento\Models\ParcelaPagamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use Database\Factories\{PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contas a Receber so oferece receber, renegociar e cancelar parcela a quem tem
 * `pagamento.editar` — a mesma permissao dos requests dessas rotas. Sem nenhuma acao
 * disponivel, o menu de tres pontinhos do titulo nao aparece (menu vazio confunde).
 */
class AcoesDaParcelaPorPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private ParcelaPagamento $parcela;

    protected function setUp(): void
    {
        parent::setUp();

        $contexto = $this->criarRedeAutenticada();
        $this->rede = $contexto['rede'];
        $this->empresa = $contexto['empresa'];

        // Titulo a prazo sem nada recebido e sem venda de origem: as unicas acoes do
        // card sao as de parcela.
        $pagamento = PagamentoFactory::new()->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'condicao_pagamento' => CondicaoPagamento::APrazo,
            'valor_total' => 200,
        ]);
        $this->parcela = ParcelaPagamentoFactory::new()->create([
            'pagamento_id' => $pagamento->id,
            'valor' => 200,
        ]);
    }

    /** @param list<string> $permissoes */
    private function entrarComPermissoes(array $permissoes): void
    {
        $this->garantirRole('Recebimentos Teste', $this->rede)->syncPermissions($permissoes);
        $usuario = $this->criarUsuarioComum($this->rede, $this->empresa, 'Recebimentos Teste');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->empresa->id]]);
    }

    public function test_quem_so_ve_pagamentos_nao_ve_acoes_da_parcela(): void
    {
        $this->entrarComPermissoes(['pagamento.ver']);

        $this->get(route('pagamentos.index'))
            ->assertOk()
            ->assertSee('#'.$this->parcela->pagamento_id)
            ->assertDontSee('Receber próxima parcela')
            ->assertDontSee(route('parcelas-pagamento.baixa-form', $this->parcela))
            ->assertDontSee(route('parcelas-pagamento.renegociar', $this->parcela))
            ->assertDontSee(route('parcelas-pagamento.cancelar', $this->parcela))
            // Sem acao nenhuma, nem o botao do menu do titulo nem o da parcela.
            ->assertDontSee('feather-more-vertical')
            ->assertDontSee('feather-more-horizontal')
            // Nem a coluna "Ações" da tabela de parcelas, que ficaria vazia.
            ->assertDontSee('<th class="text-center">Ações</th>', false);
    }

    public function test_quem_edita_pagamentos_ve_receber_renegociar_e_cancelar(): void
    {
        $this->entrarComPermissoes(['pagamento.ver', 'pagamento.editar']);

        $this->get(route('pagamentos.index'))
            ->assertOk()
            ->assertSee('Receber próxima parcela')
            ->assertSee(route('parcelas-pagamento.baixa-form', $this->parcela))
            ->assertSee(route('parcelas-pagamento.renegociar', $this->parcela))
            ->assertSee(route('parcelas-pagamento.cancelar', $this->parcela))
            ->assertSee('feather-more-vertical')
            ->assertSee('feather-more-horizontal')
            ->assertSee('<th class="text-center">Ações</th>', false);
    }

    public function test_admin_ve_as_acoes_da_parcela(): void
    {
        $this->get(route('pagamentos.index'))
            ->assertOk()
            ->assertSee('Receber próxima parcela')
            ->assertSee(route('parcelas-pagamento.renegociar', $this->parcela))
            ->assertSee(route('parcelas-pagamento.cancelar', $this->parcela));
    }
}
