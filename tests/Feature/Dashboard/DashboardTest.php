<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Enums\{StatusAgendamento, StatusParcela};
use App\Modules\Dashboard\Services\DashboardService;
use Carbon\Carbon;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cobre o modulo Dashboard:
 *  - smoke: GET dashboard autenticado retorna 200 e renderiza a view
 *  - agregacoes do DashboardService com dados semeados
 *  - escopo multi-tenant: rede A nao soma dados da rede B
 *
 * As agregacoes que dependem de BaixaPagamento/BaixaDespesa (receitaMes,
 * fluxoUltimos6Meses) ficam de fora dos asserts numericos porque nao ha
 * factory de baixa no projeto; o smoke garante que essas chamadas nao
 * quebram a renderizacao.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_autenticado_retorna_200(): void
    {
        $this->criarRedeAutenticada();

        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewIs('dashboard::dashboard');
        $response->assertViewHas('agendamentosHoje');
        $response->assertViewHas('aindaPorVir');
        $response->assertViewHas('agendaDeHoje');
        // O painel nao conta mais cadastro de clientes e servicos (visual novo, spec secao 7.2).
        $response->assertViewMissing('totalClientes');
        $response->assertViewMissing('servicosAtivos');
        $response->assertViewHas('parcelasVencendo');
    }

    public function test_dashboard_exige_autenticacao(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertRedirect(route('login'));
    }

    public function test_agendamentos_hoje_conta_apenas_do_dia(): void
    {
        $contexto = $this->criarRedeAutenticada();

        // Dois hoje, um amanha (nao deve contar).
        AgendamentoFactory::new()->count(2)->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'inicio' => today()->copy()->setTime(10, 0),
            'fim' => today()->copy()->setTime(11, 0),
        ]);
        AgendamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'inicio' => today()->copy()->addDay()->setTime(10, 0),
            'fim' => today()->copy()->addDay()->setTime(11, 0),
        ]);

        $this->assertSame(2, app(DashboardService::class)->agendamentosHoje());
    }

    public function test_contas_a_receber_soma_apenas_parcelas_pendentes(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
        ]);

        // Duas pendentes (devem somar), uma paga (nao soma).
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 100.00,
            'valor_pago' => 0,
        ]);
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 60.00,
            'valor_pago' => 10.00, // saldo de 50
        ]);
        ParcelaPagamentoFactory::new()->paga()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 200.00,
            'valor_pago' => 200.00,
        ]);

        $service = app(DashboardService::class);

        $this->assertSame(2, $service->contasReceberQuantidade());
        // Saldo: (100 - 0) + (60 - 10) = 150
        $this->assertSame(150.0, $service->contasReceberTotal());
    }

    /** @param array<string, mixed> $contexto */
    private function agendamento(array $contexto, string $inicio, StatusAgendamento $status): void
    {
        AgendamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'atendente_id' => $contexto['usuario']->id,
            'inicio' => $inicio,
            'fim' => Carbon::parse($inicio)->addMinutes(30)->format('Y-m-d H:i:s'),
            'status' => $status,
        ]);
    }

    public function test_ainda_por_vir_conta_so_os_de_hoje_a_partir_de_agora(): void
    {
        // A suite roda com APP_FUSO_LOCAL=UTC: o relogio de parede e o proprio "agora".
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $contexto = $this->criarRedeAutenticada();

        $this->agendamento($contexto, '2026-12-23 09:00:00', StatusAgendamento::Confirmado); // ja passou
        $this->agendamento($contexto, '2026-12-23 15:00:00', StatusAgendamento::Agendado);   // conta
        $this->agendamento($contexto, '2026-12-23 15:30:00', StatusAgendamento::Confirmado); // conta
        $this->agendamento($contexto, '2026-12-23 16:00:00', StatusAgendamento::Cancelado);  // nao conta
        $this->agendamento($contexto, '2026-12-23 17:00:00', StatusAgendamento::Finalizado); // nao conta
        $this->agendamento($contexto, '2026-12-24 10:00:00', StatusAgendamento::Agendado);   // amanha

        $this->assertSame(2, app(DashboardService::class)->agendamentosAindaPorVir());
        $this->get(route('dashboard'))->assertOk()->assertSee('2 ainda por vir');
    }

    public function test_sem_nenhum_ainda_por_vir_o_cartao_diz_isso(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $contexto = $this->criarRedeAutenticada();
        $this->agendamento($contexto, '2026-12-23 09:00:00', StatusAgendamento::Finalizado);

        $this->get(route('dashboard'))->assertOk()->assertSee('Nenhum ainda por vir');
    }

    public function test_agenda_de_hoje_e_o_dia_inteiro_sem_cancelados_ate_8(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $contexto = $this->criarRedeAutenticada();

        // 10 de hoje, de 08:00 a 17:00 de hora em hora: o das 08:00 ja atendido, o resto confirmado.
        foreach (range(8, 17) as $hora) {
            $status = $hora === 8 ? StatusAgendamento::Finalizado : StatusAgendamento::Confirmado;
            $this->agendamento($contexto, sprintf('2026-12-23 %02d:00:00', $hora), $status);
        }
        $this->agendamento($contexto, '2026-12-23 12:30:00', StatusAgendamento::Cancelado);
        $this->agendamento($contexto, '2026-12-24 09:00:00', StatusAgendamento::Agendado);

        $agenda = app(DashboardService::class)->agendaDeHoje();

        $this->assertSame(10, $agenda['total']);
        $this->assertCount(8, $agenda['itens']);
        $this->assertSame('08:00', $agenda['itens']->first()->inicio->format('H:i'));
        $this->assertSame('15:00', $agenda['itens']->last()->inicio->format('H:i'));
        $this->assertNotContains(StatusAgendamento::Cancelado, $agenda['itens']->pluck('status')->all());
        $this->assertTrue($agenda['itens']->first()->relationLoaded('atendente'), 'A linha mostra quem atende.');

        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('e mais 2 na agenda', $html);
        $this->assertSame(8, substr_count($html, 'data-agenda-linha'));
    }

    public function test_agenda_de_hoje_e_ainda_por_vir_sao_so_da_unidade_escolhida(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00'));
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        $daFilial = ['rede' => $contexto['rede'], 'empresa' => $filial, 'usuario' => $contexto['usuario']];

        $this->agendamento($contexto, '2026-12-23 15:00:00', StatusAgendamento::Agendado);
        $this->agendamento($daFilial, '2026-12-23 16:00:00', StatusAgendamento::Confirmado);
        $this->agendamento($daFilial, '2026-12-23 17:00:00', StatusAgendamento::Confirmado);
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        // Unidade central escolhida: a filial nao entra na lista nem no "ainda por vir".
        session(['empresa_contexto_atual' => $contexto['empresa']->id]);
        $painel = app(DashboardService::class);
        $this->assertSame(1, $painel->agendaDeHoje()['total']);
        $this->assertSame(['15:00'], $painel->agendaDeHoje()['itens']->map(fn ($a) => $a->inicio->format('H:i'))->all());
        $this->assertSame(1, $painel->agendamentosAindaPorVir());

        // Filial escolhida: so as duas dela.
        session(['empresa_contexto_atual' => $filial->id]);
        $this->assertSame(2, $painel->agendaDeHoje()['total']);
        $this->assertSame(2, $painel->agendamentosAindaPorVir());

        // "Todas": as tres.
        session()->forget('empresa_contexto_atual');
        $this->assertSame(3, $painel->agendaDeHoje()['total']);
        $this->assertSame(3, $painel->agendamentosAindaPorVir());
    }

    public function test_agenda_de_hoje_vazia_diz_isso_e_leva_a_agenda(): void
    {
        $this->criarRedeAutenticada();

        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-painel-bloco="agenda".*?Nenhum agendamento para hoje.*?#s', $html);
        $this->assertMatchesRegularExpression('#data-painel-bloco="agenda".*?href="'.preg_quote(route('agenda.index'), '#').'"[^>]*>.*?Abrir a agenda#s', $html);
        $this->assertStringNotContainsString('na agenda</', $html);
    }

    public function test_parcelas_vencendo_traz_apenas_pendentes_no_intervalo(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
        ]);

        // Vence em 3 dias, pendente -> aparece.
        $dentro = ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'data_vencimento' => today()->copy()->addDays(3)->format('Y-m-d'),
            'status' => StatusParcela::Pendente,
        ]);

        // Vence em 30 dias (fora da janela de 7 dias) -> nao aparece.
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'data_vencimento' => today()->copy()->addDays(30)->format('Y-m-d'),
            'status' => StatusParcela::Pendente,
        ]);

        // Vence em 2 dias mas ja paga -> nao aparece.
        ParcelaPagamentoFactory::new()->paga()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'data_vencimento' => today()->copy()->addDays(2)->format('Y-m-d'),
        ]);

        $parcelas = app(DashboardService::class)->parcelasVencendo();

        $this->assertCount(1, $parcelas);
        $this->assertSame($dentro->id, $parcelas->first()->id);
    }

    public function test_agendamentos_por_status_do_mes_agrega_corretamente(): void
    {
        $contexto = $this->criarRedeAutenticada();

        AgendamentoFactory::new()->confirmado()->count(2)->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'inicio' => now()->copy()->startOfMonth()->addDays(2)->setTime(9, 0),
            'fim' => now()->copy()->startOfMonth()->addDays(2)->setTime(10, 0),
        ]);
        AgendamentoFactory::new()->cancelado()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'inicio' => now()->copy()->startOfMonth()->addDays(3)->setTime(9, 0),
            'fim' => now()->copy()->startOfMonth()->addDays(3)->setTime(10, 0),
        ]);

        $distribuicao = collect(app(DashboardService::class)->agendamentosPorStatusMes())
            ->keyBy('status');

        $this->assertSame(2, $distribuicao[StatusAgendamento::Confirmado->value]['total']);
        $this->assertSame(1, $distribuicao[StatusAgendamento::Cancelado->value]['total']);
        $this->assertSame(0, $distribuicao[StatusAgendamento::Finalizado->value]['total']);
    }

    public function test_dashboard_respeita_escopo_de_rede(): void
    {
        $redeA = $this->criarRede('A');
        $redeB = $this->criarRede('B');

        // Rede A: 2 clientes + 1 agendamento hoje (reaproveita um cliente
        // existente para nao inflar a contagem via factory aninhada).
        $clientesA = ClienteFactory::new()->count(2)->create(['rede_id' => $redeA['rede']->id]);
        $servicoA = ServicoFactory::new()->avulso()->create(['rede_id' => $redeA['rede']->id]);
        AgendamentoFactory::new()->create([
            'rede_id' => $redeA['rede']->id,
            'empresa_id' => $redeA['empresa']->id,
            'cliente_id' => $clientesA->first()->id,
            'servico_id' => $servicoA->id,
            'inicio' => today()->copy()->setTime(10, 0),
            'fim' => today()->copy()->setTime(11, 0),
        ]);

        // Rede B: 5 clientes + 4 agendamentos hoje (nao devem vazar para A).
        $clientesB = ClienteFactory::new()->count(5)->create(['rede_id' => $redeB['rede']->id]);
        $servicoB = ServicoFactory::new()->avulso()->create(['rede_id' => $redeB['rede']->id]);
        AgendamentoFactory::new()->count(4)->create([
            'rede_id' => $redeB['rede']->id,
            'empresa_id' => $redeB['empresa']->id,
            'cliente_id' => $clientesB->first()->id,
            'servico_id' => $servicoB->id,
            'inicio' => today()->copy()->setTime(12, 0),
            'fim' => today()->copy()->setTime(13, 0),
        ]);

        // Logado na rede A: ve apenas os proprios numeros.
        $this->actingAs($redeA['usuario']);
        session(['empresas_atuais' => [$redeA['empresa']->id]]);

        $service = app(DashboardService::class);
        $this->assertSame(1, $service->agendamentosHoje());
        $this->assertSame(1, $service->agendaDeHoje()['total']);
        $this->assertSame([$clientesA->first()->id], $service->agendaDeHoje()['itens']->pluck('cliente_id')->all());

        // Logado na rede B: ve apenas os proprios numeros.
        $this->actingAs($redeB['usuario']);
        session(['empresas_atuais' => [$redeB['empresa']->id]]);

        $service = app(DashboardService::class);
        $this->assertSame(4, $service->agendamentosHoje());
        $this->assertSame(4, $service->agendaDeHoje()['total']);
    }
}
