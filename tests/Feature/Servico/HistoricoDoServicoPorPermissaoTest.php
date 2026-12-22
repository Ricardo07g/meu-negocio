<?php

declare(strict_types=1);

namespace Tests\Feature\Servico;

use App\Enums\StatusVendaEtapas;
use App\Modules\Servico\Models\Servico;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaEtapas;
use Database\Factories\{AgendamentoFactory, ClienteFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * A tela do servico (servicos/{servico}) so lista agendamentos e vendas em etapas (cliente,
 * atendente) a quem tem `agendamento.ver`; com so `servico.ver` mostra o cadastro.
 */
class HistoricoDoServicoPorPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const CLIENTE_AGENDADO = 'Cliente Do Agendamento';

    private const CLIENTE_ETAPAS = 'Cliente Da Venda Em Etapas';

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarServicoComHistorico(array $contexto): Servico
    {
        $rede = $contexto['rede']->id;
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $rede, 'nome' => 'Tratamento Facial']);

        AgendamentoFactory::new()->create([
            'rede_id' => $rede,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $rede, 'nome' => self::CLIENTE_AGENDADO])->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
        ]);

        VendaEtapas::create([
            'rede_id' => $rede,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $rede, 'nome' => self::CLIENTE_ETAPAS])->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
            'data' => now()->format('Y-m-d'),
            'valor_total' => 200.00,
            'qtd_etapas' => 2,
            'status' => StatusVendaEtapas::Ativo,
        ]);

        return $servico;
    }

    public function test_so_com_servico_ver_a_tela_nao_lista_agendamentos_nem_vendas(): void
    {
        $contexto = $this->criarRede();
        $servico = $this->criarServicoComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['servico.ver']);

        $this->get(route('servicos.show', $servico))
            ->assertOk()
            ->assertSee('Tratamento Facial')
            ->assertDontSee('Últimos Agendamentos')
            ->assertDontSee('Vendas em Etapas deste Serviço')
            ->assertDontSee(self::CLIENTE_AGENDADO)
            ->assertDontSee(self::CLIENTE_ETAPAS);
    }

    public function test_com_agendamento_ver_a_tela_lista_agendamentos_e_vendas_em_etapas(): void
    {
        $contexto = $this->criarRede();
        $servico = $this->criarServicoComHistorico($contexto);
        $this->entrarComPermissoes($contexto, ['servico.ver', 'agendamento.ver']);

        $this->get(route('servicos.show', $servico))
            ->assertOk()
            ->assertSee('Últimos Agendamentos')
            ->assertSee('Vendas em Etapas deste Serviço')
            ->assertSee(self::CLIENTE_AGENDADO)
            ->assertSee(self::CLIENTE_ETAPAS);
    }
}
