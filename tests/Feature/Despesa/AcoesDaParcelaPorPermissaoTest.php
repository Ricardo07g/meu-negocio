<?php

declare(strict_types=1);

namespace Tests\Feature\Despesa;

use App\Enums\CondicaoPagamento;
use App\Modules\Despesa\Models\{Despesa, ParcelaDespesa};
use App\Modules\Tenant\Models\{Empresa, Rede};
use Database\Factories\{DespesaFactory, ParcelaDespesaFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contas a Pagar so oferece pagar e cancelar parcela (e cancelar a despesa) a quem tem
 * `despesa.editar` — a mesma permissao das rotas; excluir pede `despesa.excluir`. Sem
 * nenhuma acao disponivel, o menu de tres pontinhos nao aparece.
 */
class AcoesDaParcelaPorPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Despesa $despesa;

    private ParcelaDespesa $parcela;

    protected function setUp(): void
    {
        parent::setUp();

        $contexto = $this->criarRedeAutenticada();
        $this->rede = $contexto['rede'];
        $this->empresa = $contexto['empresa'];

        $this->despesa = DespesaFactory::new()->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'condicao_pagamento' => CondicaoPagamento::APrazo,
            'valor_total' => 300,
        ]);
        $this->parcela = ParcelaDespesaFactory::new()->create([
            'despesa_id' => $this->despesa->id,
            'valor' => 300,
        ]);
    }

    /** @param list<string> $permissoes */
    private function entrarComPermissoes(array $permissoes): void
    {
        $this->garantirRole('Contas Teste', $this->rede)->syncPermissions($permissoes);
        $usuario = $this->criarUsuarioComum($this->rede, $this->empresa, 'Contas Teste');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->empresa->id]]);
    }

    public function test_quem_so_ve_despesas_nao_ve_acoes_nem_o_menu(): void
    {
        $this->entrarComPermissoes(['despesa.ver']);

        $this->get(route('despesas.index'))
            ->assertOk()
            ->assertSee('#'.$this->despesa->id)
            ->assertDontSee('Pagar próxima parcela')
            ->assertDontSee(route('parcelas-despesa.baixa-form', $this->parcela))
            ->assertDontSee(route('parcelas-despesa.cancelar', $this->parcela))
            ->assertDontSee(route('despesas.cancelar', $this->despesa))
            ->assertDontSee(route('despesas.destroy', $this->despesa).'"', false)
            ->assertDontSee('feather-more-vertical')
            ->assertDontSee('feather-more-horizontal')
            // Nem a coluna "Ações" da tabela de parcelas, que ficaria vazia.
            ->assertDontSee('<th class="text-center">Ações</th>', false);
    }

    public function test_quem_edita_despesas_ve_pagar_e_cancelar(): void
    {
        $this->entrarComPermissoes(['despesa.ver', 'despesa.editar']);

        $this->get(route('despesas.index'))
            ->assertOk()
            ->assertSee('Pagar próxima parcela')
            ->assertSee(route('parcelas-despesa.baixa-form', $this->parcela))
            ->assertSee(route('parcelas-despesa.cancelar', $this->parcela))
            ->assertSee(route('despesas.cancelar', $this->despesa))
            ->assertSee('<th class="text-center">Ações</th>', false)
            // Excluir continua dependendo de `despesa.excluir`.
            ->assertDontSee(route('despesas.destroy', $this->despesa).'"', false);
    }

    public function test_quem_so_exclui_ve_o_menu_apenas_com_excluir(): void
    {
        $this->entrarComPermissoes(['despesa.ver', 'despesa.excluir']);

        $this->get(route('despesas.index'))
            ->assertOk()
            ->assertSee('feather-more-vertical')
            ->assertSee(route('despesas.destroy', $this->despesa).'"', false)
            ->assertDontSee('Pagar próxima parcela')
            ->assertDontSee(route('parcelas-despesa.cancelar', $this->parcela))
            ->assertDontSee(route('despesas.cancelar', $this->despesa));
    }

    public function test_admin_ve_as_acoes_da_despesa(): void
    {
        $this->get(route('despesas.index'))
            ->assertOk()
            ->assertSee('Pagar próxima parcela')
            ->assertSee(route('parcelas-despesa.cancelar', $this->parcela))
            ->assertSee(route('despesas.cancelar', $this->despesa))
            ->assertSee(route('despesas.destroy', $this->despesa).'"', false);
    }
}
