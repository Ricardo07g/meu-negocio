<?php

declare(strict_types=1);

namespace Tests\Feature\Cliente;

use App\Modules\Cliente\Models\Cliente;
use App\Modules\Tenant\Models\Plano;
use Database\Factories\{ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Filtro "Situacao financeira" da lista de clientes.
 *
 * - O vencimento mora na parcela: Vencido = parcela em aberto com vencimento no passado;
 *   Pendente = em aberto sem nenhuma vencida; Em dia = nenhuma vencida.
 * - O filtro diz quem deve: so aparece (e so se aplica) com `pagamento.ver` e financeiro no
 *   plano, a mesma regra da aba Pagamentos da ficha.
 */
class FiltroSituacaoFinanceiraTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const SELETOR = 'name="situacao_financeira"';

    /** @return array{vencido: Cliente, pendente: Cliente, emDia: Cliente} */
    private function semearClientes(array $contexto): array
    {
        $base = ['rede_id' => $contexto['rede']->id, 'empresa_id' => $contexto['empresa']->id];

        $criar = function (string $nome, ?string $vencimento, bool $paga = false) use ($contexto, $base): Cliente {
            $cliente = ClienteFactory::new()->create(['rede_id' => $contexto['rede']->id, 'nome' => $nome]);

            if ($vencimento !== null) {
                $pagamento = PagamentoFactory::new()->aPrazo()->create($base + ['cliente_id' => $cliente->id]);
                $parcela = $paga ? ParcelaPagamentoFactory::new()->paga() : ParcelaPagamentoFactory::new()->pendente();
                $parcela->create($base + ['pagamento_id' => $pagamento->id, 'data_vencimento' => $vencimento]);
            }

            return $cliente;
        };

        return [
            'vencido' => $criar('Cliente Atrasado', now()->subDays(5)->toDateString()),
            'pendente' => $criar('Cliente A Vencer', now()->addDays(10)->toDateString()),
            'emDia' => $criar('Cliente Quitado', now()->subDays(20)->toDateString(), paga: true),
        ];
    }

    public function test_vencido_pendente_e_em_dia_leem_o_vencimento_da_parcela(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->semearClientes($contexto);

        $this->get(route('clientes.index', ['situacao_financeira' => 'vencido']))->assertOk()
            ->assertSee('Cliente Atrasado')
            ->assertDontSee('Cliente A Vencer')
            ->assertDontSee('Cliente Quitado');

        $this->get(route('clientes.index', ['situacao_financeira' => 'pendente']))->assertOk()
            ->assertSee('Cliente A Vencer')
            ->assertDontSee('Cliente Atrasado')
            ->assertDontSee('Cliente Quitado');

        $this->get(route('clientes.index', ['situacao_financeira' => 'em_dia']))->assertOk()
            ->assertSee('Cliente A Vencer')
            ->assertSee('Cliente Quitado')
            ->assertDontSee('Cliente Atrasado');
    }

    public function test_sem_pagamento_ver_o_filtro_nao_aparece_nem_se_aplica(): void
    {
        $contexto = $this->criarRede();
        $this->semearClientes($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver']);

        $this->get(route('clientes.index', ['situacao_financeira' => 'vencido']))->assertOk()
            ->assertDontSee(self::SELETOR, false)
            ->assertSee('Cliente Atrasado')
            ->assertSee('Cliente A Vencer')
            ->assertSee('Cliente Quitado');
    }

    public function test_com_pagamento_ver_o_filtro_aparece(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'pagamento.ver']);

        $this->get(route('clientes.index'))->assertOk()->assertSee(self::SELETOR, false);
    }

    public function test_licenca_sem_financeiro_esconde_o_filtro(): void
    {
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'pagamento.ver']);

        $this->get(route('clientes.index'))->assertOk()->assertDontSee(self::SELETOR, false);
    }
}
