<?php

declare(strict_types=1);

namespace Tests\Feature\MultiEmpresa;

use App\Modules\Tenant\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A unidade na faixa de cima (visual novo, etapa 2, spec secao 6): so nas telas que mostram dados por
 * unidade e ja tinham o filtro; nelas o filtro do meio da tela sai. Nunca um seletor sem efeito.
 */
class UnidadeNoTopoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @return array{0: array<string, mixed>, 1: Empresa} */
    private function adminComDuasUnidades(): array
    {
        $contexto = $this->criarRedeAutenticada();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        session(['empresas_atuais' => [$contexto['empresa']->id, $filial->id]]);

        return [$contexto, $filial];
    }

    private function topo(string $html): string
    {
        $this->assertSame(1, preg_match('#<form[^>]*data-unidade-no-topo[^>]*>.*?</form>#s', $html, $form), 'o seletor do topo');

        return $form[0];
    }

    public function test_seletor_vai_para_o_topo_e_o_filtro_do_meio_sai_nas_telas_por_unidade(): void
    {
        [$contexto, $filial] = $this->adminComDuasUnidades();

        foreach (['dashboard', 'agenda.index', 'vendas.index', 'pagamentos.index', 'despesas.index', 'contas.index', 'formas-pagamento.index', 'movimentos-estoque.index'] as $rota) {
            $html = (string) $this->get(route($rota))->assertOk()->getContent();
            $topo = $this->topo($html);

            $this->assertStringContainsString('Unidade', $topo, $rota);
            $this->assertStringContainsString('<option value="todas"', $topo, $rota);
            $this->assertStringContainsString('Todas as unidades', $topo, $rota);
            $this->assertStringContainsString('>Filial Norte<', str_replace(["\n", '  '], '', $topo), $rota);
            $this->assertStringNotContainsString('data-filtro-empresa', $html, $rota.': o filtro do meio precisa sair');
        }
    }

    public function test_seletor_nao_aparece_com_uma_unidade_so(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-unidade-no-topo', false);
        $this->get(route('pagamentos.index'))->assertOk()->assertDontSee('data-unidade-no-topo', false);
    }

    public function test_seletor_nao_aparece_em_cadastro_telas_da_rede_e_caixa(): void
    {
        [$contexto] = $this->adminComDuasUnidades();

        foreach (['clientes.index', 'clientes.create', 'servicos.index', 'usuarios.index', 'caixas.index', 'despesas.create'] as $rota) {
            $this->get(route($rota))->assertOk()->assertDontSee('data-unidade-no-topo', false);
        }
        $this->get(route('vendas.create', ['empresa_id' => $contexto['empresa']->id]))->assertOk()->assertDontSee('data-unidade-no-topo', false);

        // O Caixa exige uma unidade so e continua com o proprio seletor.
        $this->get(route('caixas.index'))->assertSee('data-filtro-empresa', false);
    }

    public function test_trocar_mantem_os_outros_filtros_e_volta_para_a_primeira_pagina(): void
    {
        $this->adminComDuasUnidades();

        $topo = $this->topo((string) $this->get(route('pagamentos.index', ['q' => 'Ana', 'status' => 'pendente', 'page' => 3]))->getContent());

        $this->assertStringContainsString('action="'.route('pagamentos.index').'"', $topo);
        $this->assertStringContainsString('method="get"', $topo);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="q" value="Ana">#', $topo);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="status" value="pendente">#', $topo);
        $this->assertStringNotContainsString('name="page"', $topo);
        $this->assertStringNotContainsString('type="hidden" name="empresa_id"', $topo);
        $this->assertStringContainsString('<select id="unidade-no-topo" name="empresa_id"', $topo);
        $this->assertStringContainsString('data-submeter-ao-mudar', $topo);
    }

    public function test_seletor_mostra_a_unidade_em_contexto(): void
    {
        [, $filial] = $this->adminComDuasUnidades();

        $topo = $this->topo((string) $this->get(route('pagamentos.index', ['empresa_id' => $filial->id]))->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<option value="'.$filial->id.'"\s+selected#', $topo);
        $this->assertSame($filial->id, (int) session('empresa_contexto_atual'));
    }

    public function test_trocar_so_a_unidade_nao_acende_filtros_ativos(): void
    {
        // A unidade saiu do formulario de filtros: escolhe-la no topo nao e um filtro da tela. Sem isto,
        // o celular abria "Filtros ativos" com todos os campos vazios.
        [, $filial] = $this->adminComDuasUnidades();

        foreach (['pagamentos.index', 'despesas.index', 'contas.index', 'formas-pagamento.index', 'movimentos-estoque.index', 'vendas.index'] as $rota) {
            $this->get(route($rota, ['empresa_id' => $filial->id]))->assertOk()->assertDontSee('ativos</span>', false);
        }
        $this->get(route('pagamentos.index', ['empresa_id' => $filial->id, 'q' => 'Ana']))->assertOk()->assertSee('ativos</span>', false);
    }

    public function test_trocar_mantem_os_filtros_em_lista(): void
    {
        $this->adminComDuasUnidades();

        $topo = $this->topo((string) $this->get(route('pagamentos.index', ['situacao' => ['vencida', 'parcial'], 'origem' => ['tipo' => 'venda']]))->getContent());

        $this->assertStringContainsString('<input type="hidden" name="situacao[]" value="vencida">', $topo);
        $this->assertStringContainsString('<input type="hidden" name="situacao[]" value="parcial">', $topo);
        $this->assertStringContainsString('<input type="hidden" name="origem[tipo]" value="venda">', $topo);
    }

    public function test_painel_sem_nenhum_numero_nao_mostra_o_seletor_sem_efeito(): void
    {
        // Duas unidades e nenhum numero no painel: trocar a unidade nao mudaria nada na tela (spec secao 6).
        $contexto = $this->criarRede();
        $filial = $this->criarEmpresaExtra($contexto['rede']->id, 'Filial Norte');
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Funcionario');
        $usuario->empresas()->attach($filial->id, ['rede_id' => $contexto['rede']->id]);

        $this->actingAs($usuario)->get(route('dashboard'))->assertOk()
            ->assertSee('data-painel-bloco="boas-vindas"', false)
            ->assertDontSee('data-unidade-no-topo', false);

        // Com a agenda, o painel muda por unidade e o seletor volta.
        $usuario->givePermissionTo('agendamento.ver');
        $this->actingAs($usuario->fresh())->get(route('dashboard'))->assertOk()->assertSee('data-unidade-no-topo', false);
    }

    public function test_filtro_da_tela_sem_empresa_id_mantem_a_unidade_escolhida(): void
    {
        [, $filial] = $this->adminComDuasUnidades();
        $this->get(route('pagamentos.index', ['empresa_id' => $filial->id]))->assertOk();

        // O formulario de filtros da tela ja nao manda empresa_id: a unidade fica pela sessao.
        $this->get(route('pagamentos.index', ['q' => 'Ana']))->assertOk();
        $this->assertSame($filial->id, (int) session('empresa_contexto_atual'));
    }
}
