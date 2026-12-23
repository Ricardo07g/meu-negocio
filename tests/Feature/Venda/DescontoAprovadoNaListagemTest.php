<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/** A venda com desconto aprovado se reconhece na lista e conta a historia no detalhe (spec 2026-12-22, secao 12). */
class DescontoAprovadoNaListagemTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.fuso_local' => 'America/Sao_Paulo']);
        $this->travelTo(CarbonImmutable::parse('2026-12-23 17:30:00', 'UTC'));
        $this->montarLoja();
        $this->vendedor->forceFill(['nome' => 'Joana Vendas'])->saveQuietly();
        $this->gerente->forceFill(['nome' => 'Carlos Gerente'])->saveQuietly();
    }

    /** @return array<string, array{string, string}> */
    public static function tipos(): array
    {
        return ['produto' => ['vendaDeProduto', '8,7%'], 'servico unico' => ['vendaDeServicoUnico', '10%'], 'etapas' => ['vendaDeEtapas', '10%']];
    }

    #[DataProvider('tipos')]
    public function test_etiqueta_vermelha_nos_tres_tipos(string $venda, string $percentual): void
    {
        $this->vendaAprovada($this->{$venda}());

        $this->get(route('vendas.index'))->assertOk()
            ->assertSee('data-etiqueta-desconto="aprovado"', false)
            ->assertSee("Desconto {$percentual} · aprovado")
            ->assertSee('Desconto aprovado');
    }

    public function test_desconto_dentro_do_limite_segue_cinza_e_sem_quadro(): void
    {
        $this->entrarComo($this->vendedor);
        $venda = $this->vendaDeProduto(['recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 225]]]);
        $venda['itens'][0]['valor_cobrado'] = 97.5;
        $this->post(route('vendas.store'), $venda)->assertSessionHas('sucesso');

        $this->get(route('vendas.index'))->assertOk()
            ->assertSee('Desconto 2,17%')
            ->assertDontSee('· aprovado')
            ->assertDontSee('Desconto aprovado');
    }

    public function test_detalhe_conta_quem_pediu_quem_aprovou_e_por_que(): void
    {
        // O Admin le a venda: nenhum dos dois nomes vem do cabecalho da pagina.
        $pedido = $this->pedidoDoVendedor();
        $this->travel(3)->minutes();
        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');
        $this->entrarComo($this->vendedor);
        $this->post(route('vendas.store'), $this->vendaDeProduto() + ['aprovacao_id' => $pedido->id])->assertSessionHas('sucesso');
        $this->entrarComo($this->loja['usuario']);

        $this->get(route('vendas.show', ['produto', $pedido->refresh()->pagamento->venda_produto_id]))->assertOk()
            ->assertSeeInOrder(['Desconto aprovado', 'Joana Vendas', '23/12/2026 às 14:30', 'Cliente antiga, compra todo mes', 'Carlos Gerente', '23/12/2026 às 14:33', 'a distância']);
    }

    public function test_motivo_com_html_sai_como_texto(): void
    {
        $pedido = $this->vendaAprovada();
        $pedido->forceFill(['motivo' => '<script>alert(1)</script>'])->saveQuietly();

        $this->get(route('vendas.show', ['produto', $pedido->pagamento->venda_produto_id]))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('<script>alert(1)</script>');
    }

    public function test_quem_aprovou_continua_no_detalhe_depois_de_sair_da_equipe(): void
    {
        $pedido = $this->vendaAprovada();
        $this->gerente->delete();

        $this->get(route('vendas.show', ['produto', $pedido->pagamento->venda_produto_id]))->assertOk()->assertSee('Carlos Gerente');
        $this->get(route('vendas.index'))->assertOk()->assertSee('Carlos Gerente');
    }

    /** O quadro de cada cartao le a aprovacao e as duas pessoas: carregadas junto, nao venda a venda. */
    public function test_listagem_nao_consulta_a_aprovacao_venda_a_venda(): void
    {
        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('vendas.index'))->assertOk();
            $total = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "aprovacoes_desconto"') || str_contains($q['query'], 'from "usuarios"'))->count();
            DB::disableQueryLog();

            return $total;
        };

        $this->vendaAprovada();
        $this->vendaAprovada($this->vendaDeServicoUnico());
        $antes = $consultas();
        $this->vendaAprovada();
        $this->vendaAprovada($this->vendaDeServicoUnico(['horario' => '15:00']));

        $this->assertSame($antes, $consultas());
    }
}
