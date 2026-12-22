<?php

declare(strict_types=1);

namespace Tests\Feature\Cliente;

use App\Enums\StatusVendaEtapas;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Tenant\Models\{Empresa, Plano, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaEtapas;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * A ficha do cliente (clientes/{cliente}) mostra o historico conforme a permissao de cada
 * area, nao a do cadastro: vendas em etapas e agendamentos com `agendamento.ver`; pagamentos
 * com `pagamento.ver` e o financeiro no plano da empresa. A primeira aba visivel abre ativa.
 */
class HistoricoDoClientePorPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const SERVICO_AGENDADO = 'Drenagem Linfatica Agendada';

    private const SERVICO_ETAPAS = 'Pacote Etapas Exclusivo';

    private const VALOR_PAGAMENTO = '4.321,00';

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarClienteComHistorico(array $contexto): Cliente
    {
        $rede = $contexto['rede']->id;
        $empresa = $contexto['empresa']->id;
        $cliente = ClienteFactory::new()->create(['rede_id' => $rede, 'nome' => 'Joana Historico']);

        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $rede, 'nome' => self::SERVICO_AGENDADO]);
        $agendamento = AgendamentoFactory::new()->create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
        ]);

        $servicoEtapas = ServicoFactory::new()->etapas(2)->create(['rede_id' => $rede, 'nome' => self::SERVICO_ETAPAS]);
        VendaEtapas::create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'cliente_id' => $cliente->id,
            'servico_id' => $servicoEtapas->id,
            'atendente_id' => $contexto['usuario']->id,
            'data' => now()->format('Y-m-d'),
            'valor_total' => 200.00,
            'qtd_etapas' => 2,
            'status' => StatusVendaEtapas::Ativo,
        ]);

        PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'cliente_id' => $cliente->id,
            'agendamento_id' => $agendamento->id,
            'valor_total' => 4321.00,
        ]);

        return $cliente;
    }

    public function test_so_com_cliente_ver_a_ficha_nao_mostra_agendamentos_vendas_nem_pagamentos(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver']);

        $this->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertSee('Joana Historico')
            ->assertDontSee('id="agendamentosTab"', false)
            ->assertDontSee('id="etapasTab"', false)
            ->assertDontSee('id="pagamentosTab"', false)
            ->assertDontSee(self::SERVICO_AGENDADO)
            ->assertDontSee(self::SERVICO_ETAPAS)
            ->assertDontSee(self::VALOR_PAGAMENTO);
    }

    public function test_com_agendamento_ver_mostra_agendamentos_e_vendas_em_etapas_sem_pagamentos(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'agendamento.ver']);

        $this->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertSee('id="agendamentosTab"', false)
            ->assertSee('tab-pane fade show active p-0" id="etapasTab"', false)
            ->assertSee(self::SERVICO_AGENDADO)
            ->assertSee(self::SERVICO_ETAPAS)
            ->assertDontSee('id="pagamentosTab"', false)
            ->assertDontSee(self::VALOR_PAGAMENTO);
    }

    public function test_com_pagamento_ver_e_plano_com_financeiro_mostra_pagamentos_como_aba_ativa(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'pagamento.ver']);

        $this->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertSee('tab-pane fade show active p-0" id="pagamentosTab"', false)
            ->assertSee(self::VALOR_PAGAMENTO)
            ->assertDontSee('id="agendamentosTab"', false)
            ->assertDontSee(self::SERVICO_ETAPAS);
    }

    public function test_com_pagamento_ver_mas_plano_sem_financeiro_nao_mostra_pagamentos(): void
    {
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $cliente = $this->criarClienteComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'pagamento.ver']);

        $this->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertDontSee('id="pagamentosTab"', false)
            ->assertDontSee(self::VALOR_PAGAMENTO);
    }

    public function test_admin_ve_as_tres_abas_do_historico(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $cliente = $this->criarClienteComHistorico($contexto);

        $this->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertSee('id="etapasTab"', false)
            ->assertSee('id="agendamentosTab"', false)
            ->assertSee('id="pagamentosTab"', false)
            ->assertSee(self::SERVICO_AGENDADO)
            ->assertSee(self::VALOR_PAGAMENTO);
    }
}
