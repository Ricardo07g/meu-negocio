<?php

declare(strict_types=1);

namespace Tests\Feature\Despesa;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo, TipoFormaPagamento};
use App\Modules\Despesa\Models\Despesa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Com "Todas as empresas" o formulario de despesa nao dizia em que unidade gravar: o envio caia
 * em "erro inesperado" (empresa_id nulo). Agora ele pergunta a unidade.
 */
class DespesaEmVariasUnidadesTest extends TestCase
{
    use RefreshDatabase;

    public function test_com_varias_unidades_a_despesa_pergunta_e_grava_na_unidade_escolhida(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        $this->get(route('despesas.create'))
            ->assertOk()
            ->assertSee('name="empresa_id"', false)
            ->assertSee('Filial Norte');

        $this->post(route('despesas.store'), [
            'empresa_id' => $filial->id,
            'nome' => 'Aluguel da filial',
            'mes_referencia' => now()->format('Y-m-01'),
            'data_emissao' => now()->toDateString(),
            'valor_total' => 1200,
            'condicao_pagamento' => CondicaoPagamento::APrazo->value,
            'numero_parcelas' => 2,
            'forma_recebimento_prazo' => FormaRecebimentoPrazo::cases()[0]->value,
            'forma_pagamento' => $this->formaPagamento($contexto['rede'], TipoFormaPagamento::Pix)->id,
            'primeiro_vencimento' => now()->addMonth()->toDateString(),
        ])->assertSessionHasNoErrors()->assertSessionMissing('erro');

        $despesa = Despesa::withoutGlobalScopes()->where('nome', 'Aluguel da filial')->firstOrFail();
        $this->assertSame($filial->id, (int) $despesa->empresa_id);
    }
}
