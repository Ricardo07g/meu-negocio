<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\TipoFormaPagamento;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaProduto;
use Database\Factories\{ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, View};
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O desconto aparece onde a venda aparece (spec 2026-12-22, secao 12): etiqueta cinza na
 * listagem, quadro no detalhe e linhas no recibo. Venda anterior a regra (titulo sem preco de
 * tabela) nao ganha etiqueta: nao se sabe o desconto dela.
 */
class DescontoNaListagemTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRedeAutenticada();
    }

    private function pix(): int
    {
        return FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Pix->value)->firstOrFail()->id;
    }

    private function venderProduto(float $tabela, float $cobrado): VendaProduto
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->ctx['rede']->id, 'valor_venda' => $tabela, 'quantidade' => 10]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'produto',
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1, 'valor_cobrado' => $cobrado]],
            'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => $cobrado]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        return VendaProduto::latest('id')->firstOrFail();
    }

    private function venderServicoUnico(float $tabela, float $cobrado, string $horario = '10:00'): Agendamento
    {
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->ctx['rede']->id, 'valor' => $tabela]);

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->ctx['usuario']->id,
            'data' => now()->addDay()->format('Y-m-d'),
            'horario' => $horario,
            'valor_cobrado' => $cobrado,
            'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => $cobrado]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        return Agendamento::latest('id')->firstOrFail();
    }

    public function test_etiqueta_cinza_com_o_percentual(): void
    {
        $this->venderProduto(200.00, 194.00);

        $this->get(route('vendas.index'))
            ->assertOk()
            ->assertSee('data-etiqueta-desconto', false)
            ->assertSee('Desconto 3%');
    }

    public function test_percentual_quebrado_com_uma_casa(): void
    {
        $this->venderProduto(230.00, 210.00);

        $this->get(route('vendas.index'))->assertOk()->assertSee('Desconto 8,7%');
    }

    public function test_sem_desconto_sem_etiqueta(): void
    {
        $this->venderProduto(100.00, 100.00);

        $this->get(route('vendas.index'))->assertOk()->assertDontSee('data-etiqueta-desconto', false);
    }

    public function test_acrescimo_sem_etiqueta(): void
    {
        $this->venderProduto(100.00, 110.00);

        $this->get(route('vendas.index'))->assertOk()->assertDontSee('data-etiqueta-desconto', false);
    }

    public function test_venda_antiga_sem_valor_tabela_sem_etiqueta(): void
    {
        $this->venderProduto(200.00, 150.00);
        Pagamento::query()->update(['valor_tabela' => null, 'vendedor_id' => null]);

        $this->get(route('vendas.index'))->assertOk()->assertDontSee('data-etiqueta-desconto', false);

        $venda = VendaProduto::firstOrFail();
        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertDontSee('Total de tabela');
    }

    public function test_detalhe_mostra_tabela_desconto_e_vendedor(): void
    {
        $perfil = $this->garantirRole('Vendedor', $this->ctx['rede']);
        $perfil->syncPermissions(['agendamento.ver', 'agendamento.criar']);
        $perfil->forceFill(['limite_desconto' => 10])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $vendedor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Vendedor');
        $vendedor->forceFill(['nome' => 'Carla Vendedora'])->saveQuietly();
        $this->actingAs($vendedor);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);

        $venda = $this->venderProduto(200.00, 190.00);

        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertSee('Total de tabela')
            ->assertSee('R$ 200,00')
            ->assertSee('R$ 10,00 (5%)')
            ->assertSee('Vendido por')
            ->assertSee('Carla Vendedora')
            ->assertSee('Limite de quem vendeu')
            ->assertSee('10%');
    }

    public function test_detalhe_da_venda_de_produto_mostra_o_vendedor_uma_vez(): void
    {
        $venda = $this->venderProduto(200.00, 190.00);

        $html = $this->get(route('vendas.show', ['produto', $venda->id]))->assertOk()->getContent();

        $this->assertStringContainsString('Vendido por', $html);
        $this->assertStringNotContainsString('>Vendedor</div>', $html);
    }

    public function test_venda_antiga_de_produto_ainda_mostra_o_vendedor(): void
    {
        $venda = $this->venderProduto(200.00, 150.00);
        Pagamento::query()->update(['valor_tabela' => null, 'vendedor_id' => null]);

        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertSee('>Vendedor</div>', false)
            ->assertDontSee('Vendido por');
    }

    /** O detalhe de cada cartao le quem vendeu: a listagem carrega junto, sem uma consulta por venda. */
    public function test_listagem_nao_consulta_o_vendedor_venda_a_venda(): void
    {
        $consultasAoVendedor = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('vendas.index'))->assertOk();
            $consultas = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "usuarios"'))->count();
            DB::disableQueryLog();

            return $consultas;
        };

        $this->venderProduto(100.00, 90.00);
        $this->venderServicoUnico(100.00, 95.00);
        $antes = $consultasAoVendedor();

        $this->venderProduto(100.00, 90.00);
        $this->venderProduto(100.00, 90.00);
        $this->venderServicoUnico(100.00, 95.00, '14:00');

        $this->assertSame($antes, $consultasAoVendedor());
    }

    /** Quem deu o desconto continua no detalhe depois que a pessoa sai da equipe. */
    public function test_detalhe_mostra_quem_vendeu_mesmo_depois_de_excluido(): void
    {
        $perfil = $this->garantirRole('Vendedor', $this->ctx['rede']);
        $perfil->syncPermissions(['agendamento.ver', 'agendamento.criar']);
        $perfil->forceFill(['limite_desconto' => 10])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $vendedor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Vendedor');
        $vendedor->forceFill(['nome' => 'Carla Vendedora'])->saveQuietly();
        $this->actingAs($vendedor);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
        $venda = $this->venderProduto(200.00, 190.00);

        $this->actingAs($this->ctx['usuario']);
        $vendedor->delete();

        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertSee('Carla Vendedora');
    }

    /** Sem ninguem logado (comando, seed) o limite tambem fica vazio, mas nao foi um administrador. */
    public function test_venda_sem_vendedor_nao_diz_que_foi_administrador(): void
    {
        $venda = $this->venderProduto(200.00, 150.00);
        Pagamento::query()->update(['vendedor_id' => null, 'limite_desconto_vendedor' => null]);

        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertSee('Limite de quem vendeu')
            ->assertDontSee('Sem limite (administrador)');
    }

    /** Cada cartao de etapas lista as sessoes com o atendente: carregado junto, nao sessao a sessao. */
    public function test_listagem_nao_consulta_o_atendente_sessao_a_sessao(): void
    {
        $servico = ServicoFactory::new()->etapas(2)->create(['rede_id' => $this->ctx['rede']->id, 'valor' => 200.00]);
        $vender = function (array $dias) use ($servico): void {
            $this->post(route('vendas.store'), [
                'tipo_venda' => 'servico',
                'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->ctx['rede']->id])->id,
                'servico_id' => $servico->id,
                'atendente_id' => $this->ctx['usuario']->id,
                'horario' => '10:00',
                'datas' => array_map(fn (int $d) => now()->addDays($d)->format('Y-m-d'), $dias),
                'valor_total' => 100.00 * count($dias),
                'recebimentos' => [['forma_pagamento_id' => $this->pix(), 'valor' => 100.00 * count($dias)]],
                'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
            ])->assertSessionHas('sucesso');
        };
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('vendas.index'))->assertOk();
            $total = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "usuarios"'))->count();
            DB::disableQueryLog();

            return $total;
        };

        $vender([1, 8]);
        $antes = $consultas();
        $vender([2, 9, 16]);

        $this->assertSame($antes, $consultas());
    }

    /** Vendido acima da tabela: o detalhe nomeia o acrescimo, como o recibo. */
    public function test_detalhe_do_unico_acima_da_tabela_mostra_o_acrescimo(): void
    {
        $agendamento = $this->venderServicoUnico(100.00, 120.00);

        $this->get(route('vendas.show', ['unico', $agendamento->id]))
            ->assertOk()
            ->assertSee('Acréscimo')
            ->assertSee('R$ 20,00');
    }

    public function test_detalhe_sem_acrescimo_nao_mostra_a_linha(): void
    {
        $agendamento = $this->venderServicoUnico(100.00, 90.00);

        $this->get(route('vendas.show', ['unico', $agendamento->id]))
            ->assertOk()
            ->assertDontSee('Acréscimo');
    }

    public function test_detalhe_da_venda_do_admin_diz_sem_limite(): void
    {
        $venda = $this->venderProduto(200.00, 150.00);

        $this->get(route('vendas.show', ['produto', $venda->id]))
            ->assertOk()
            ->assertSee('R$ 50,00 (25%)')
            ->assertSee('Sem limite (administrador)');
    }

    public function test_unico_lista_o_valor_cobrado(): void
    {
        $this->venderServicoUnico(200.00, 180.00);

        $this->get(route('vendas.index'))
            ->assertOk()
            ->assertSee('R$ 180,00')
            ->assertSee('Desconto 10%');
    }

    public function test_filtro_de_valor_do_unico_usa_o_cobrado(): void
    {
        $this->venderServicoUnico(200.00, 150.00);

        $this->get(route('vendas.index', ['valor_max' => 160]))->assertOk()->assertSee('Desconto 25%');
        $this->get(route('vendas.index', ['valor_min' => 190]))->assertOk()->assertDontSee('Desconto 25%');
    }

    public function test_recibo_do_unico_mostra_o_desconto(): void
    {
        $agendamento = $this->venderServicoUnico(200.00, 180.00);

        // O recibo e um PDF: o que importa e o que a view recebe.
        $dados = null;
        View::composer('venda::recibo', function ($view) use (&$dados) {
            $dados = $view->getData();
        });

        $this->get(route('vendas.recibo', ['tipo' => 'unico', 'id' => $agendamento->id]))->assertOk();

        $this->assertEquals(200.00, $dados['subtotal']);
        $this->assertEquals(20.00, $dados['desconto']);
        $this->assertEquals(0.00, $dados['acrescimo']);
        $this->assertEquals(180.00, $dados['valorTotal']);
    }
}
