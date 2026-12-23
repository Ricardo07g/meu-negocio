<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\{SituacaoAprovacaoDesconto, TipoFormaPagamento};
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Caixa\Services\CaixaService;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\HorarioAtendimento;
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaProduto};
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use App\Support\Relogio;
use Carbon\CarbonImmutable;
use Database\Factories\{AgendamentoFactory, AprovacaoDeDescontoFactory};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * O vendedor pede a aprovacao do desconto acima do limite dele (spec 2026-12-22, secao 11): o
 * servidor monta a foto da venda, guarda o motivo e da 15 minutos. Pedir nao grava venda nenhuma.
 */
class PedidoDeDescontoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'));
        $this->montarLoja();
        $this->entrarComo($this->vendedor);
    }

    private function assertNadaFoiVendido(): void
    {
        $this->assertSame(0, Pagamento::withoutGlobalScopes()->count());
        $this->assertSame(0, VendaProduto::withoutGlobalScopes()->count());
        $this->assertSame(10, (int) $this->shampoo->fresh()->quantidade);
    }

    private function naTrilha(DescricaoAtividade $descricao): int
    {
        return Atividade::withoutGlobalScopes()->where('description', $descricao->value)->count();
    }

    private function frase(DescricaoAtividade $descricao): string
    {
        $linha = Atividade::withoutGlobalScopes()->where('description', $descricao->value)->latest('id')->firstOrFail();
        $this->assertSame($this->loja['rede']->id, $linha->rede_id);
        $this->assertSame($this->loja['empresa']->id, $linha->empresa_id);

        return app(Narrador::class)->narrar([$linha], $this->loja['rede']->id)->sole()->frase;
    }

    // ── Pedir ─────────────────────────────────────────────────────────────

    public function test_pede_e_guarda_foto_motivo_limite_e_prazo(): void
    {
        $resposta = $this->pedirAprovacao()->assertCreated();

        $pedido = $this->pedido((int) $resposta->json('id'));
        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $pedido->situacao);
        $this->assertSame($this->vendedor->id, $pedido->solicitante_id);
        $this->assertSame($this->loja['rede']->id, $pedido->rede_id);
        $this->assertSame($this->loja['empresa']->id, $pedido->empresa_id);
        $this->assertSame('produto', $pedido->tipo);
        $this->assertEquals(230.00, (float) $pedido->valor_tabela);
        $this->assertEquals(210.00, (float) $pedido->valor_cobrado);
        $this->assertEquals(8.70, (float) $pedido->percentual);
        $this->assertEquals(5.00, (float) $pedido->limite_solicitante);
        $this->assertSame('Cliente antiga, compra todo mes', $pedido->motivo);
        $this->assertSame(64, strlen($pedido->impressao));
        $this->assertSame('Maria Souza', $pedido->foto['nome_cliente']);
        $this->assertCount(2, $pedido->foto['linhas']);
        $this->assertTrue($pedido->expira_em->equalTo(now()->addMinutes(15)));
        $this->assertSame('produto', $pedido->formulario['tipo_venda']);
        $this->assertArrayNotHasKey('motivo', $pedido->formulario);

        $resposta->assertJson(['situacao' => 'pendente', 'aprovador' => null, 'motivo_recusa' => null, 'segundos_restantes' => 900]);
        $this->assertNadaFoiVendido();
        $this->assertSame("{$this->vendedor->nome} pediu aprovação de 8,7% de desconto numa venda", $this->frase(DescricaoAtividade::PediuAprovacaoDeDesconto));
    }

    public function test_preco_adulterado_no_pedido_e_ignorado(): void
    {
        $venda = $this->vendaDeProduto();
        $venda['itens'][0] += ['valor_unitario' => 90, 'valor_tabela' => 90, 'desconto' => 0];

        $pedido = $this->pedido((int) $this->pedirAprovacao($venda + ['valor_tabela' => 210, 'percentual' => 1, 'limite_solicitante' => 90])->assertCreated()->json('id'));

        $this->assertEquals(230.00, (float) $pedido->valor_tabela);
        $this->assertEquals(8.70, (float) $pedido->percentual);
        $this->assertEquals(5.00, (float) $pedido->limite_solicitante);
    }

    public function test_pede_para_servico_unico(): void
    {
        $pedido = $this->pedido((int) $this->pedirAprovacao($this->vendaDeServicoUnico())->assertCreated()->json('id'));

        $this->assertSame('unico', $pedido->tipo);
        $this->assertEquals(10.00, (float) $pedido->percentual);
        $this->assertSame(['2026-12-25 10:00'], $pedido->foto['servico']['sessoes']);
        $this->assertSame(0, Agendamento::withoutGlobalScopes()->count());
    }

    public function test_pede_para_servico_em_etapas(): void
    {
        $pedido = $this->pedido((int) $this->pedirAprovacao($this->vendaDeEtapas())->assertCreated()->json('id'));

        $this->assertSame('etapas', $pedido->tipo);
        $this->assertEquals(200.00, (float) $pedido->valor_tabela);
        $this->assertSame(['2026-12-25 10:00', '2027-01-01 10:00'], $pedido->foto['servico']['sessoes']);
        $this->assertSame(0, Agendamento::withoutGlobalScopes()->count());
    }

    public function test_pedir_de_novo_cancela_o_anterior(): void
    {
        $primeiro = $this->pedidoDoVendedor();
        $segundo = $this->pedidoDoVendedor();

        $primeiro->refresh();
        $this->assertSame(SituacaoAprovacaoDesconto::Cancelado, $primeiro->situacao);
        $this->assertNull($primeiro->formulario);
        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $segundo->situacao);
    }

    public function test_pedir_de_novo_cancela_tambem_a_aprovacao_ainda_nao_usada(): void
    {
        $primeiro = $this->pedidoDoVendedor();
        $primeiro->forceFill(['situacao' => SituacaoAprovacaoDesconto::Aprovado])->save();

        $this->pedidoDoVendedor();

        $this->assertSame(SituacaoAprovacaoDesconto::Cancelado, $primeiro->fresh()->situacao);
    }

    /** O pedido novo nem chegou a valer: o que ja esperava continua esperando. */
    public function test_pedido_novo_recusado_mantem_o_anterior(): void
    {
        $primeiro = $this->pedidoDoVendedor();
        $this->ocupar('2026-12-25 10:00');

        $this->pedirAprovacao($this->vendaDeServicoUnico())->assertUnprocessable();

        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $primeiro->fresh()->situacao);
    }

    /** A regra "um vivo por vendedor" e do banco: nem dois processos ao mesmo tempo criam dois. */
    public function test_o_banco_recusa_dois_pedidos_vivos_da_mesma_pessoa(): void
    {
        $novo = fn (SituacaoAprovacaoDesconto $situacao) => AprovacaoDeDescontoFactory::new()->create(['solicitante_id' => $this->vendedor->id, 'situacao' => $situacao]);
        $novo(SituacaoAprovacaoDesconto::Recusado);
        $novo(SituacaoAprovacaoDesconto::Usado);
        $novo(SituacaoAprovacaoDesconto::Pendente);

        $this->expectException(UniqueConstraintViolationException::class);

        $novo(SituacaoAprovacaoDesconto::Aprovado);
    }

    public function test_vendedores_diferentes_podem_ter_pedidos_ao_mesmo_tempo(): void
    {
        $outro = $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor');
        $primeiro = $this->pedidoDoVendedor();
        $this->entrarComo($outro);
        $this->pedirAprovacao()->assertCreated();

        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $primeiro->fresh()->situacao);
    }

    // ── Situacao, cancelar e vencer ───────────────────────────────────────

    public function test_situacao_conta_quem_decidiu_e_por_que(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $pedido->forceFill([
            'situacao' => SituacaoAprovacaoDesconto::Recusado, 'aprovador_id' => $this->gerente->id,
            'motivo_recusa' => 'Margem apertada', 'decidido_em' => now(),
        ])->save();

        $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertExactJson([
            'id' => $pedido->id, 'situacao' => 'recusado', 'aprovador' => $this->gerente->nome,
            'motivo_recusa' => 'Margem apertada', 'segundos_restantes' => 0,
        ]);
    }

    public function test_cancelar_destrava(): void
    {
        $pedido = $this->pedidoDoVendedor();

        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id))->assertOk()->assertJson(['situacao' => 'cancelado']);

        $this->assertSame(SituacaoAprovacaoDesconto::Cancelado, $pedido->fresh()->situacao);
        $this->assertNull(app(AprovacoesDeDesconto::class)->vivaDe($this->vendedor));
        $this->assertSame("{$this->vendedor->nome} cancelou o próprio pedido de desconto", $this->frase(DescricaoAtividade::CancelouPedidoDeDesconto));
    }

    /** A tela ainda dizia "aguardando": cancelar no escuro jogaria fora a resposta que acabou de chegar. */
    public function test_editar_com_a_tela_atrasada_nao_cancela_o_que_ja_foi_decidido(): void
    {
        $pedido = $this->pedidoDoVendedor();
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);

        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id), ['situacao' => 'pendente'])
            ->assertOk()->assertJson(['situacao' => 'aprovado', 'aprovador' => $this->loja['usuario']->nome]);
        $this->assertSame(SituacaoAprovacaoDesconto::Aprovado, $pedido->fresh()->situacao);

        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id), ['situacao' => 'aprovado'])->assertOk()->assertJson(['situacao' => 'cancelado']);
        $this->assertSame(SituacaoAprovacaoDesconto::Cancelado, $pedido->fresh()->situacao);
    }

    public function test_cancelar_com_situacao_desconhecida_e_recusado(): void
    {
        $pedido = $this->pedidoDoVendedor();

        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id), ['situacao' => 'usado'])->assertUnprocessable()->assertJsonValidationErrors('situacao');

        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $pedido->fresh()->situacao);
    }

    public function test_cancelar_nao_mexe_em_pedido_ja_recusado(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $pedido->forceFill(['situacao' => SituacaoAprovacaoDesconto::Recusado])->save();

        $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id))->assertOk()->assertJson(['situacao' => 'recusado']);

        $this->assertSame(0, $this->naTrilha(DescricaoAtividade::CancelouPedidoDeDesconto));
    }

    public function test_vence_depois_de_15_minutos_e_vai_para_a_trilha(): void
    {
        $pedido = $this->pedidoDoVendedor();

        $this->travel(14)->minutes();
        $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertJson(['situacao' => 'pendente', 'segundos_restantes' => 60]);

        $this->travel(1)->minutes();
        foreach ([1, 2] as $_) {
            $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertJson(['situacao' => 'vencido', 'segundos_restantes' => 0]);
        }

        $this->assertNull($pedido->fresh()->formulario);
        $this->assertSame(1, $this->naTrilha(DescricaoAtividade::PedidoDeDescontoVenceu));
        $this->assertSame("O pedido de desconto de {$this->vendedor->nome} venceu", $this->frase(DescricaoAtividade::PedidoDeDescontoVenceu));
    }

    /** Quem leu primeiro so estava com a pagina aberta: o vencimento nao leva o computador dessa pessoa. */
    public function test_o_vencimento_na_trilha_nao_tem_a_origem_de_quem_leu(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->travel(15)->minutes();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh)')->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertJson(['situacao' => 'vencido']);

        $linha = Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::PedidoDeDescontoVenceu->value)->sole();
        $this->assertNull($linha->causer_id);
        $this->assertNull($linha->ip);
        $this->assertNull($linha->navegador);
        $this->assertFalse($linha->properties->has('request_id'));
        $this->assertSame($this->loja['rede']->id, $linha->rede_id);

        $pediu = Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::PediuAprovacaoDeDesconto->value)->sole();
        $this->assertNotNull($pediu->ip, 'Quem age de verdade continua com a origem.');
        $this->assertSame('Cliente antiga, compra todo mes', $pediu->properties['motivo']);
    }

    public function test_aprovacao_que_vence_sem_uso_diz_isso_na_trilha(): void
    {
        $pedido = $this->pedidoDoVendedor();
        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->loja['usuario']);
        $this->travel(15)->minutes();

        $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()
            ->assertJson(['situacao' => 'vencido', 'aprovador' => $this->loja['usuario']->nome]);

        $this->assertStringContainsString('venceu sem ser usada', $this->frase(DescricaoAtividade::PedidoDeDescontoVenceu));
    }

    public function test_pedido_vencido_nao_impede_um_novo(): void
    {
        $velho = $this->pedidoDoVendedor();
        $this->travel(20)->minutes();

        $this->pedidoDoVendedor();

        $this->assertSame(SituacaoAprovacaoDesconto::Vencido, $velho->fresh()->situacao);
        $this->assertSame(0, $this->naTrilha(DescricaoAtividade::CancelouPedidoDeDesconto));
    }

    /** A tela consulta a cada 5 s: os baldes do throttle nao podem se somar. */
    public function test_consultar_a_situacao_nao_gasta_o_limite_de_pedidos(): void
    {
        $pedido = $this->pedidoDoVendedor();
        for ($i = 0; $i < 12; $i++) {
            $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk();
        }

        $this->pedirAprovacao()->assertCreated();
    }

    // ── Recusas ───────────────────────────────────────────────────────────

    public function test_recusa_sem_motivo(): void
    {
        $this->pedirAprovacao(motivo: '   ')->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    public function test_recusa_motivo_com_mais_de_300_caracteres(): void
    {
        $this->pedirAprovacao(motivo: str_repeat('a', 301))->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->pedirAprovacao(motivo: str_repeat('a', 300))->assertCreated();
    }

    /** O navegador conta a quebra de linha como 1 caractere e a envia como 2 (CRLF). */
    public function test_quebra_de_linha_no_motivo_conta_como_um_caractere(): void
    {
        $motivo = str_repeat('a', 149)."\r\n".str_repeat('b', 150);

        $id = (int) $this->pedirAprovacao(motivo: $motivo)->assertCreated()->json('id');

        $this->assertSame(str_replace("\r\n", "\n", $motivo), $this->pedido($id)->motivo);
    }

    /** O limite subiu com a tela aberta: a recusa leva o limite de agora, para a tela voltar a "Salvar venda". */
    public function test_dentro_do_limite_a_recusa_devolve_o_limite_atual(): void
    {
        $this->garantirRole('Vendedor', $this->loja['rede'])->forceFill(['limite_desconto' => 15])->save();
        $this->entrarComo($this->vendedor);
        $this->pedirAprovacao()->assertUnprocessable()->assertJson(['codigo' => 'dentro_do_limite', 'limite' => 15]);

        $this->entrarComo($this->loja['usuario']);
        $this->pedirAprovacao()->assertUnprocessable()->assertJson(['codigo' => 'dentro_do_limite'])->assertJsonPath('limite', null);
    }

    public function test_recusa_quantidade_ou_valor_que_nao_cabe_no_banco(): void
    {
        $item = fn (array $mudou): array => ['itens' => [$mudou + ['produto_id' => $this->shampoo->id, 'quantidade' => 1, 'valor_cobrado' => 90]]];

        $this->pedirAprovacao($this->vendaDeProduto($item(['quantidade' => 100001])))->assertUnprocessable()->assertJsonValidationErrors('itens.0.quantidade');
        $this->pedirAprovacao($this->vendaDeProduto($item(['valor_cobrado' => 100000000])))->assertUnprocessable()->assertJsonValidationErrors('itens.0.valor_cobrado');
        $this->pedirAprovacao($this->vendaDeEtapas(['valor_total' => 100000000]))->assertUnprocessable()->assertJsonValidationErrors('valor_total');
        $this->pedirAprovacao($this->vendaDeServicoUnico(['valor_cobrado' => 100000000]))->assertUnprocessable()->assertJsonValidationErrors('valor_cobrado');
    }

    public function test_recusa_pedido_dentro_do_limite(): void
    {
        $venda = $this->vendaDeProduto(['itens' => [['produto_id' => $this->shampoo->id, 'quantidade' => 1, 'valor_cobrado' => 95]], 'recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 95]]]);

        $this->pedirAprovacao($venda)->assertUnprocessable()
            ->assertJson(['message' => 'Esta venda está dentro do seu limite. Salve sem pedir aprovação.']);
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    public function test_admin_nao_precisa_pedir(): void
    {
        $this->entrarComo($this->loja['usuario']);

        $this->pedirAprovacao()->assertUnprocessable()->assertJsonPath('message', 'Esta venda está dentro do seu limite. Salve sem pedir aprovação.');
    }

    public function test_recusa_cobranca_de_atendimento(): void
    {
        $agendamento = AgendamentoFactory::new()->create([
            'rede_id' => $this->loja['rede']->id, 'empresa_id' => $this->loja['empresa']->id,
            'cliente_id' => $this->cliente->id, 'atendente_id' => $this->loja['usuario']->id,
        ]);

        $this->pedirAprovacao($this->vendaDeServicoUnico(['agendamento_id' => $agendamento->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('agendamento_id');
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    public function test_recusa_soma_dos_recebimentos_errada(): void
    {
        $this->pedirAprovacao($this->vendaDeProduto(['recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 200]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('recebimentos');
    }

    public function test_recusa_dinheiro_com_o_caixa_fechado(): void
    {
        $venda = $this->vendaDeProduto(['recebimentos' => [['forma_pagamento_id' => $this->forma(TipoFormaPagamento::Dinheiro), 'valor' => 210]]]);

        $this->pedirAprovacao($venda)->assertUnprocessable()
            ->assertJson(['message' => 'É necessário abrir o caixa de hoje desta empresa para registrar vendas à vista.']);

        app(CaixaService::class)->abrir(0, Relogio::hoje());
        $this->pedirAprovacao($venda)->assertCreated();
    }

    public function test_recusa_horario_ocupado_no_servico_unico(): void
    {
        $this->ocupar('2026-12-25 10:00');

        $this->pedirAprovacao($this->vendaDeServicoUnico())->assertUnprocessable()
            ->assertJson(['message' => 'Conflito de horário: o profissional já possui agendamento neste período.']);
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    public function test_recusa_sessao_ocupada_nas_etapas_e_diz_qual(): void
    {
        $this->ocupar('2027-01-01 10:00');

        $mensagem = (string) $this->pedirAprovacao($this->vendaDeEtapas())->assertUnprocessable()->json('message');

        $this->assertStringContainsString('01/01/2027 às 10:00', $mensagem);
        $this->assertStringNotContainsString('25/12/2026', $mensagem);
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    /** Duas sessoes da propria venda no mesmo horario: a agenda ainda nao as tem para a consulta achar. */
    public function test_recusa_sessoes_da_mesma_venda_que_se_sobrepoem(): void
    {
        $dia = now()->addDays(2)->format('Y-m-d');

        $mensagem = (string) $this->pedirAprovacao($this->vendaDeEtapas(['datas' => [$dia, $dia], 'horarios' => ['10:00', '10:15']]))
            ->assertUnprocessable()->json('message');
        $this->assertStringContainsString('25/12/2026 às 10:15', $mensagem);

        $this->pedirAprovacao($this->vendaDeEtapas(['datas' => [$dia, $dia], 'horarios' => ['10:00', '10:30']]))->assertCreated();
    }

    public function test_recusa_pedido_fora_do_expediente(): void
    {
        $this->expedienteAte('18:00');

        $unico = (string) $this->pedirAprovacao($this->vendaDeServicoUnico(['horario' => '20:00']))->assertUnprocessable()->json('message');
        $etapas = (string) $this->pedirAprovacao($this->vendaDeEtapas(['horarios' => ['10:00', '20:00']]))->assertUnprocessable()->json('message');

        $this->assertStringContainsStringIgnoringCase('expediente', $unico);
        $this->assertStringContainsString('01/01/2027 às 20:00', $etapas);
        $this->assertStringNotContainsString('25/12/2026', $etapas);
        $this->assertSame(0, AprovacaoDeDesconto::count());
    }

    public function test_quem_pode_encaixar_pede_fora_do_expediente(): void
    {
        $this->expedienteAte('18:00');
        $this->entrarComo($this->pessoa('Vendedor Lider', 5, ['agendamento.ver', 'agendamento.criar', 'agendamento.forcar_horario']));

        $this->pedirAprovacao($this->vendaDeServicoUnico(['horario' => '20:00']))->assertCreated();
        $this->pedirAprovacao($this->vendaDeEtapas(['horario' => '20:00']))->assertCreated();
    }

    public function test_sem_permissao_de_vender_nao_pede(): void
    {
        $this->entrarComo($this->pessoa('Estoquista', 5, ['produto.ver']));

        $this->pedirAprovacao()->assertForbidden();
        $this->assertSame(0, AprovacaoDeDesconto::withoutGlobalScopes()->count());
    }

    // ── Isolamento ────────────────────────────────────────────────────────

    public function test_so_quem_pediu_ve_e_cancela(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $outraRede = $this->criarRede('outra');

        $estranhos = [
            'da mesma unidade' => $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor'),
            'de outra unidade' => $this->criarUsuarioComum($this->loja['rede'], $filial, 'Vendedor'),
            'de outra rede' => $outraRede['usuario'],
            'quem aprova' => $this->gerente,
        ];

        foreach ($estranhos as $qual => $pessoa) {
            $this->entrarComo($pessoa);
            $this->assertSame(404, $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->status(), $qual);
            $this->assertSame(404, $this->postJson(route('vendas.aprovacao.cancelar', $pedido->id))->status(), $qual);
        }

        $this->assertSame(SituacaoAprovacaoDesconto::Pendente, $pedido->fresh()->situacao);
    }

    /** O vendedor de duas unidades que troca o filtro continua dono do proprio pedido. */
    public function test_trocar_o_filtro_de_unidade_nao_esconde_o_proprio_pedido(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $this->vendedor->empresas()->attach($filial->id, ['rede_id' => $this->loja['rede']->id]);
        $this->entrarComo($this->vendedor, [$this->loja['empresa']->id, $filial->id]);
        session(['empresa_contexto_atual' => $filial->id]);

        $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertJson(['situacao' => 'pendente']);
    }

    private function expedienteAte(string $fim): void
    {
        foreach (range(0, 6) as $dia) {
            HorarioAtendimento::create([
                'rede_id' => $this->loja['rede']->id, 'empresa_id' => $this->loja['empresa']->id,
                'dia_semana' => $dia, 'hora_inicio' => '08:00', 'hora_fim' => $fim, 'ativo' => true,
            ]);
        }
    }

    private function ocupar(string $inicio): void
    {
        AgendamentoFactory::new()->create([
            'rede_id' => $this->loja['rede']->id, 'empresa_id' => $this->loja['empresa']->id,
            'cliente_id' => $this->cliente->id, 'atendente_id' => $this->loja['usuario']->id,
            'inicio' => $inicio, 'fim' => CarbonImmutable::parse($inicio)->addMinutes(30),
        ]);
    }
}
