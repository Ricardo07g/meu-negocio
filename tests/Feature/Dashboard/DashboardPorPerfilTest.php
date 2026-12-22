<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Modules\Conta\Services\ContaService;
use App\Modules\Dashboard\Services\DashboardService;
use App\Modules\Dashboard\Support\BlocosDoPainel;
use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\{CaixaFactory, LancamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * O painel inicial mostra a cada pessoa so os numeros que o perfil dela abriria pelo menu: a
 * recepcao nao ve receita, despesa, saldo de conta nem o que ha a receber; o financeiro nao ve a
 * agenda. Cada bloco segue a permissao da tela de onde o numero vem (`BlocosDoPainel`).
 */
class DashboardPorPerfilTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissoes
     * @return array{usuario: Usuario, contexto: array<string, mixed>}
     */
    private function funcionario(array $permissoes, string $planoSlug = Plano::PRO): array
    {
        $contexto = $this->criarRede(planoSlug: $planoSlug);
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Funcionario');
        $usuario->givePermissionTo($permissoes);

        return ['usuario' => $usuario, 'contexto' => $contexto];
    }

    private function painel(Usuario $usuario): TestResponse
    {
        return $this->actingAs($usuario)->get(route('dashboard'))->assertOk();
    }

    public function test_recepcao_nao_ve_nenhum_numero_financeiro(): void
    {
        ['usuario' => $recepcao] = $this->funcionario(['agendamento.ver', 'cliente.ver', 'servico.ver']);

        $this->painel($recepcao)
            ->assertSee('Agendamentos hoje')
            ->assertSee('Clientes cadastrados')
            ->assertSee('Serviços cadastrados')
            ->assertSee('data-painel-bloco="agenda"', false)
            ->assertDontSee('Receita do mês')
            ->assertDontSee('Despesas do mês')
            ->assertDontSee('Caixa de hoje')
            ->assertDontSee('A receber')
            ->assertDontSee('data-painel-bloco="financeiro"', false)
            ->assertDontSee('id="chart-fluxo"', false)
            ->assertDontSee(route('contas.index'), false)
            ->assertDontSee(route('pagamentos.index'), false);
    }

    public function test_financeiro_ve_o_resultado_e_nao_ve_a_agenda(): void
    {
        ['usuario' => $financeiro] = $this->funcionario(['financeiro.ver', 'pagamento.ver']);

        $this->painel($financeiro)
            ->assertSee('Receita do mês')
            ->assertSee('Despesas do mês')
            ->assertSee('Caixa de hoje')
            ->assertSee('A receber nos próximos 7 dias')
            ->assertSee('id="chart-fluxo"', false)
            ->assertDontSee('Agendamentos hoje')
            ->assertDontSee('data-painel-bloco="agenda"', false)
            ->assertDontSee('id="chart-status"', false)
            // Sem `conta.ver`: o card de contas (saldo da gaveta e extrato) nao aparece.
            ->assertDontSee(route('contas.index'), false);
    }

    public function test_conta_ver_libera_so_o_card_de_contas(): void
    {
        ['usuario' => $usuario] = $this->funcionario(['conta.ver']);

        $this->painel($usuario)
            ->assertSee('data-painel-bloco="financeiro"', false)
            ->assertSee(route('contas.index'), false)
            ->assertSee('Extrato')
            ->assertDontSee('Receita do mês')
            ->assertDontSee('A receber');
    }

    public function test_admin_ve_todos_os_blocos(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Agendamentos hoje')
            ->assertSee('Receita do mês')
            ->assertSee('Caixa de hoje')
            ->assertSee('A receber nos próximos 7 dias')
            // Texto do proprio card: o link de contas tambem esta no menu lateral.
            ->assertSee('Ver todas as contas')
            ->assertSee('id="chart-fluxo"', false)
            ->assertSee('id="chart-status"', false);
    }

    public function test_licenca_sem_financeiro_esconde_os_blocos_de_dinheiro_ate_do_admin(): void
    {
        // As telas de destino estao atras do `verificar.plano:financeiro`, como o menu.
        $contexto = $this->criarRede(planoSlug: Plano::GRATIS);

        $this->painel($contexto['usuario'])
            ->assertSee('Agendamentos hoje')
            ->assertDontSee('Receita do mês')
            ->assertDontSee('Caixa de hoje')
            ->assertDontSee('data-painel-bloco="financeiro"', false)
            ->assertDontSee(route('caixas.index'), false)
            ->assertDontSee(route('despesas.create'), false);
    }

    public function test_sem_nenhuma_permissao_mostra_as_boas_vindas_sem_numeros(): void
    {
        ['usuario' => $usuario] = $this->funcionario([]);

        $this->painel($usuario)
            ->assertSee('data-painel-bloco="boas-vindas"', false)
            ->assertSee('fale com o administrador da conta')
            ->assertDontSee('class="card stretch stretch-full kpi-card"', false)
            ->assertDontSee('data-painel-bloco="atalhos"', false)
            ->assertDontSee('apexcharts', false);
    }

    public function test_bloco_fora_do_perfil_nem_e_calculado(): void
    {
        $this->criarRedeAutenticada();

        $dados = app(DashboardService::class)->indicadores(new BlocosDoPainel(
            agenda: true, clientes: false, servicos: false, resultado: false, caixa: false, aReceber: false, contas: false,
        ));

        $this->assertArrayHasKey('agendamentosHoje', $dados);
        foreach (['receitaMes', 'despesaMes', 'fluxoUltimos6Meses', 'caixasAbertos', 'totalContasReceber', 'parcelasVencendo', 'saldoPorConta', 'totalClientes'] as $chave) {
            $this->assertArrayNotHasKey($chave, $dados, "{$chave} nao pode ser calculado para quem nao ve o bloco.");
        }
    }

    public function test_atalhos_seguem_a_permissao_da_tela_de_destino(): void
    {
        // Os dois antes do primeiro login: perfil de rede so se cria sem ninguem de outra rede logado.
        ['usuario' => $recepcao] = $this->funcionario(['agendamento.ver', 'agendamento.criar', 'cliente.ver', 'cliente.criar']);
        ['usuario' => $financeiro] = $this->funcionario(['financeiro.ver', 'despesa.ver', 'despesa.criar']);

        $this->painel($recepcao)
            ->assertSee('data-painel-bloco="atalhos"', false)
            ->assertSee(route('vendas.create'), false)
            ->assertSee(route('clientes.create'), false)
            ->assertDontSee(route('despesas.create'), false)
            ->assertDontSee('Caixa do dia');

        $this->painel($financeiro)
            ->assertSee(route('despesas.create'), false)
            ->assertSee('Caixa do dia')
            ->assertDontSee(route('vendas.create'), false)
            ->assertDontSee(route('clientes.create'), false);
    }

    public function test_atalho_de_criar_exige_poder_listar(): void
    {
        // Depois de salvar, a tela volta para a listagem: quem cria sem listar gravaria e cairia
        // em "sem permissao". O atalho so aparece com as duas.
        ['usuario' => $usuario] = $this->funcionario(['agendamento.criar', 'cliente.criar', 'financeiro.ver', 'despesa.criar']);

        $this->painel($usuario)
            ->assertDontSee(route('vendas.create'), false)
            ->assertDontSee(route('clientes.create'), false)
            ->assertDontSee(route('despesas.create'), false)
            ->assertSee('Caixa do dia');
    }

    public function test_caixa_de_hoje_soma_as_unidades_do_filtro_e_respeita_a_unidade_escolhida(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        app(ContaService::class)->semearPadrao($contexto['rede']->id, $filial->id);

        foreach ([[$contexto['empresa']->id, 100.00], [$filial->id, 50.00]] as [$empresaId, $abertura]) {
            CaixaFactory::new()->aberto()->create([
                'rede_id' => $contexto['rede']->id,
                'empresa_id' => $empresaId,
                'usuario_id' => $contexto['usuario']->id,
                'saldo_abertura' => $abertura,
            ]);
        }
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        $this->get(route('dashboard', ['empresa_id' => 'todas']))->assertOk()
            ->assertSee('R$ 150,00')
            ->assertSee('2 caixas abertos hoje');

        // Escolhendo a filial, so o caixa dela: o da unidade central nao entra na soma.
        $this->get(route('dashboard', ['empresa_id' => $filial->id]))->assertOk()
            ->assertSee('Aberto hoje com R$ 50,00')
            ->assertDontSee('R$ 150,00')
            ->assertDontSee('caixas abertos hoje');
    }

    public function test_grafico_de_6_meses_no_dia_31_nao_pula_mes(): void
    {
        $this->criarRedeAutenticada();
        $this->travelTo(now()->setDate(2026, 7, 31)->setTime(12, 0));

        $meses = app(DashboardService::class)->fluxoUltimos6Meses();

        // 31/07 menos 5 meses transbordava para 03/03 e fevereiro sumia.
        $this->assertCount(6, $meses);
        $this->assertSame('Fev/26', $meses[0]['label']);
        $this->assertSame('Jul/26', $meses[5]['label']);
    }

    public function test_caixa_de_hoje_mostra_o_que_ha_na_gaveta_e_nao_so_a_abertura(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $caixa = CaixaFactory::new()->aberto()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'saldo_abertura' => 100.00,
        ]);
        LancamentoFactory::new()->credito()->create(['conta_id' => $caixa->conta_id, 'caixa_id' => $caixa->id, 'valor' => 50.00]);
        LancamentoFactory::new()->debito()->create(['conta_id' => $caixa->conta_id, 'caixa_id' => $caixa->id, 'valor' => 20.00]);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Na gaveta agora')
            ->assertSee('R$ 130,00')
            ->assertSee('Aberto hoje com R$ 100,00');
    }

    public function test_contas_dizem_a_unidade_quando_o_filtro_tem_varias(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        app(ContaService::class)->semearPadrao($contexto['rede']->id, $filial->id);

        // "Todas as empresas": o Admin opera nas duas unidades.
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        $this->get(route('dashboard', ['empresa_id' => 'todas']))->assertOk()
            // Na linha da conta (o nome da unidade tambem aparece no filtro do topo).
            ->assertSee('· Filial Norte')
            ->assertSee('· '.$contexto['empresa']->nome);
    }
}
