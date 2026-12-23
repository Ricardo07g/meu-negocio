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
            // Cadastro nao e numero do dia: os dois cartoes sairam do painel (spec secao 7.2).
            ->assertDontSee('Clientes cadastrados')
            ->assertDontSee('Serviços cadastrados')
            ->assertSee('data-painel-bloco="agenda"', false)
            ->assertDontSee('Receita do mês')
            ->assertDontSee('Despesas do mês')
            ->assertDontSee('Caixa de hoje')
            ->assertDontSee('data-painel-bloco="caixa"', false)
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
            ->assertDontSee('data-painel-numero', false)
            ->assertDontSee('data-painel-bloco="caixa"', false)
            ->assertDontSee('data-painel-bloco="atalhos"', false)
            ->assertDontSee('apexcharts', false);
    }

    public function test_bloco_fora_do_perfil_nem_e_calculado(): void
    {
        $this->criarRedeAutenticada();

        $dados = app(DashboardService::class)->indicadores(new BlocosDoPainel(
            agenda: true, resultado: false, caixa: false, aReceber: false, contas: false,
        ));

        foreach (['agendamentosHoje', 'aindaPorVir', 'agendaDeHoje', 'agendamentosPorStatusMes'] as $chave) {
            $this->assertArrayHasKey($chave, $dados);
        }
        foreach (['receitaMes', 'despesaMes', 'fluxoUltimos6Meses', 'caixasAbertos', 'unidadesNoFiltro', 'totalContasReceber', 'parcelasVencendo', 'saldoPorConta', 'totalClientes', 'servicosAtivos'] as $chave) {
            $this->assertArrayNotHasKey($chave, $dados, "{$chave} nao pode ser calculado para quem nao ve o bloco.");
        }

        $soCaixa = app(DashboardService::class)->indicadores(new BlocosDoPainel(
            agenda: false, resultado: false, caixa: true, aReceber: false, contas: false,
        ));
        $this->assertArrayHasKey('unidadesNoFiltro', $soCaixa);
        foreach (['agendamentosHoje', 'aindaPorVir', 'agendaDeHoje', 'agendamentosPorStatusMes'] as $chave) {
            $this->assertArrayNotHasKey($chave, $soCaixa, "{$chave} nao pode ser calculado para quem nao ve a agenda.");
        }
    }

    public function test_painel_nao_tem_mais_atalhos(): void
    {
        // Decisao do dono: os atalhos repetiam o menu. No celular, a barra azul faz esse papel.
        $this->criarRedeAutenticada();

        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-painel-bloco="atalhos"', $html);
        preg_match('#<main class="nxl-content">.*</main>#s', $html, $miolo);
        foreach (['vendas.create', 'clientes.create', 'despesas.create'] as $rota) {
            $this->assertStringNotContainsString(route($rota), $miolo[0], $rota);
        }
    }

    public function test_aviso_do_caixa_fechado_leva_ao_caixa_e_some_para_quem_nao_ve_o_caixa(): void
    {
        // Antes do primeiro login: perfil de rede so se cria sem ninguem de outra rede logado.
        ['usuario' => $recepcao] = $this->funcionario(['agendamento.ver', 'cliente.ver']);
        $this->criarRedeAutenticada();

        $html = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-painel-bloco="caixa".*?Caixa de hoje fechado.*?href="'.preg_quote(route('caixas.index'), '#').'"[^>]*>\s*Abrir caixa#s', $html);

        $this->actingAs($recepcao)->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-painel-bloco="caixa"', false)
            ->assertDontSee('Abrir caixa');
    }

    public function test_quem_ve_o_caixa_mas_nao_abre_ve_o_aviso_com_ver_caixa(): void
    {
        // O botao promete o que a tela deixa fazer: abrir o caixa pede `financeiro.criar`.
        ['usuario' => $usuario] = $this->funcionario(['financeiro.ver']);

        $html = (string) $this->painel($usuario)->getContent();
        $this->assertMatchesRegularExpression('#data-painel-bloco="caixa".*?Caixa de hoje fechado.*?href="'.preg_quote(route('caixas.index'), '#').'"[^>]*>\s*Ver caixa#s', $html);
        $this->assertStringNotContainsString('Abrir caixa', $html);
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

        $html = (string) $this->get(route('dashboard', ['empresa_id' => 'todas']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="mn-aviso mn-aviso-verde[^"]*" data-painel-bloco="caixa"#', $html);
        $this->assertStringContainsString('Caixas de hoje abertos · R$ 150,00 na gaveta', $html);

        // Escolhendo a filial, so o caixa dela: o da unidade central nao entra na soma.
        $this->get(route('dashboard', ['empresa_id' => $filial->id]))->assertOk()
            ->assertSee('Caixa de hoje aberto · R$ 50,00 na gaveta')
            ->assertSee('Ver caixa')
            ->assertDontSee('R$ 150,00')
            ->assertDontSee('caixas abertos');
    }

    public function test_com_todas_as_unidades_e_so_parte_aberta_o_aviso_fica_amarelo(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        app(ContaService::class)->semearPadrao($contexto['rede']->id, $filial->id);
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $filial->id,
            'usuario_id' => $contexto['usuario']->id,
            'saldo_abertura' => 50.00,
        ]);
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        $html = (string) $this->get(route('dashboard', ['empresa_id' => 'todas']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="mn-aviso mn-aviso-amarelo[^"]*" data-painel-bloco="caixa"#', $html);
        $this->assertStringContainsString('1 de 2 caixas abertos · R$ 50,00 na gaveta', $html);
        $this->assertMatchesRegularExpression('#data-painel-bloco="caixa".*?Ver caixa#s', $html);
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

    public function test_unidade_sem_financeiro_nao_conta_como_caixa_fechado(): void
    {
        // No Gratis a unidade nao tem caixa: com "Todas", ela nao pode deixar o aviso amarelo para sempre.
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Gratis');
        $filial->update(['plano_id' => Plano::where('slug', Plano::GRATIS)->value('id')]);
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'usuario_id' => $contexto['usuario']->id,
            'saldo_abertura' => 80.00,
        ]);
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        $html = (string) $this->get(route('dashboard', ['empresa_id' => 'todas']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="mn-aviso mn-aviso-verde[^"]*" data-painel-bloco="caixa"#', $html);
        $this->assertStringContainsString('Caixa de hoje aberto · R$ 80,00 na gaveta', $html);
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
            ->assertSee('Caixa de hoje aberto · R$ 130,00 na gaveta');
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
