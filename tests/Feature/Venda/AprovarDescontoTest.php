<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Exceptions\NegocioException;
use App\Modules\Auditoria\Enums\{DescricaoAtividade, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use Carbon\CarbonImmutable;
use Database\Factories\AprovacaoDeDescontoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * Quem aprova o desconto dos outros (spec 2026-12-22, secoes 9 e 11): o Admin, ou quem tem
 * `desconto.aprovar` e limite para aquele desconto. Nunca o proprio pedido, nunca sem motivo ao
 * recusar, e sempre conferido na hora de decidir.
 */
class AprovarDescontoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private const JA_DECIDIDO = 'Este pedido já foi decidido ou venceu. Atualize a página.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'));
        $this->montarLoja();
    }

    /** @param array<string, mixed> $atributos */
    private function novoPedido(float $tabela = 230, float $cobrado = 210, ?Usuario $de = null, array $atributos = []): AprovacaoDeDesconto
    {
        return AprovacaoDeDescontoFactory::new()->valores($tabela, $cobrado)->create($atributos + [
            'solicitante_id' => ($de ?? $this->vendedor)->id, 'empresa_id' => $this->loja['empresa']->id,
        ]);
    }

    private function frase(DescricaoAtividade $descricao): string
    {
        $linha = Atividade::withoutGlobalScopes()->where('description', $descricao->value)->sole();

        return app(Narrador::class)->narrar([$linha], $this->loja['rede']->id)->sole()->frase;
    }

    private function assertNinguemDecide(Usuario $pessoa, AprovacaoDeDesconto $pedido, int $status = 403): void
    {
        $this->entrarComo($pessoa);
        $this->assertSame($status, $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->status(), 'aprovar');
        $this->assertSame($status, $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => 'Nao'])->status(), 'recusar');
        $this->assertSame($status, $this->get(route('aprovacoes-desconto.show', $pedido->id))->status(), 'ver');
        $this->assertSame(Situacao::Pendente, $pedido->fresh()->situacao);
    }

    // ── Alcada ────────────────────────────────────────────────────────────

    public function test_gerente_aprova_dentro_do_proprio_teto(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->travel(10)->minutes();
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))
            ->assertRedirect(route('aprovacoes-desconto.index'))
            ->assertSessionHas('sucesso', "Desconto de 8,7% aprovado. {$this->vendedor->nome} tem 15 minutos para salvar a venda.");

        $pedido->refresh();
        $this->assertSame(Situacao::Aprovado, $pedido->situacao);
        $this->assertSame($this->gerente->id, $pedido->aprovador_id);
        $this->assertTrue($pedido->decidido_em->equalTo(now()));
        $this->assertTrue($pedido->expira_em->equalTo(now()->addMinutes(15)), 'A aprovacao conta 15 minutos novos.');
        $this->assertNotNull($pedido->formulario, 'O vendedor ainda precisa da tela preenchida.');
        $this->assertSame("{$this->gerente->nome} aprovou 8,7% de desconto pedido por {$this->vendedor->nome}", $this->frase(DescricaoAtividade::AprovouDesconto));
    }

    public function test_desconto_igual_ao_teto_cabe(): void
    {
        $pedido = $this->novoPedido(100, 90);
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');

        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
    }

    public function test_admin_aprova_qualquer_desconto(): void
    {
        $pedido = $this->novoPedido(100, 50);
        $this->entrarComo($this->loja['usuario']);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');

        $this->assertSame(Situacao::Aprovado, $pedido->fresh()->situacao);
    }

    public function test_sem_a_permissao_nao_decide_mesmo_com_limite(): void
    {
        $this->assertNinguemDecide($this->pessoa('Vendedor Senior', 50, ['agendamento.ver', 'agendamento.criar']), $this->novoPedido());
    }

    public function test_acima_do_teto_nao_decide(): void
    {
        $this->assertNinguemDecide($this->gerente, $this->novoPedido(100, 89.99));
    }

    public function test_ninguem_decide_o_proprio_pedido(): void
    {
        $this->assertNinguemDecide($this->gerente, $this->novoPedido(de: $this->gerente));
    }

    /** A tentativa de decidir sem poder diz, na trilha, o que e de quem (e nao o nome tecnico da rota). */
    public function test_tentativa_negada_cita_o_pedido_na_trilha(): void
    {
        $this->vendedor->forceFill(['nome' => 'Joana'])->saveQuietly();
        $this->gerente->forceFill(['nome' => 'Carlos'])->saveQuietly();
        $pedido = $this->novoPedido(100, 50);
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertForbidden();

        $negada = Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::AcaoNegada->value)->get();
        $numero = app(Narrador::class)->narrar($negada, (int) $this->loja['rede']->id)->sole()->frase;
        $this->assertStringStartsWith('Carlos tentou aprovar o pedido de desconto ', $numero);
        $this->assertStringEndsWith(' de Joana, sem permissão', $numero);
    }

    public function test_quem_virou_admin_nao_decide_o_proprio_pedido(): void
    {
        $pedido = $this->novoPedido();
        $this->vendedor->syncRoles([PerfilAcesso::admin()]);

        $this->assertNinguemDecide($this->vendedor, $pedido);
    }

    /** 3.001,00 em 30.000,00 e 10,0033%: a tela diz "10%", e nao cabe em 10%. */
    public function test_desconto_que_arredonda_para_o_teto_nao_cabe(): void
    {
        $pedido = $this->novoPedido(30000, 26999);
        $this->assertEquals(10.00, (float) $pedido->percentual);

        $this->entrarComo($this->gerente);
        $this->get(route('aprovacoes-desconto.index'))->assertOk()->assertDontSee(route('aprovacoes-desconto.show', $pedido->id), false);
        $this->assertNinguemDecide($this->gerente, $pedido);
    }

    public function test_perfil_rebaixado_com_a_tela_aberta_nao_decide(): void
    {
        $pedido = $this->novoPedido();
        $this->entrarComo($this->gerente);
        $this->get(route('aprovacoes-desconto.show', $pedido->id))->assertOk();

        $this->garantirRole('Gerente', $this->loja['rede'])->forceFill(['limite_desconto' => 5])->save();

        $this->assertNinguemDecide($this->gerente, $pedido);
    }

    // ── Decisao ───────────────────────────────────────────────────────────

    public function test_recusa_guarda_o_motivo_e_vira_ponto_de_atencao(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => 'Margem apertada'])
            ->assertRedirect(route('aprovacoes-desconto.index'))
            ->assertSessionHas('sucesso', "Pedido de {$this->vendedor->nome} recusado.");

        $pedido->refresh();
        $this->assertSame(Situacao::Recusado, $pedido->situacao);
        $this->assertSame('Margem apertada', $pedido->motivo_recusa);
        $this->assertSame($this->gerente->id, $pedido->aprovador_id);
        $this->assertNull($pedido->formulario);
        $this->assertSame("{$this->gerente->nome} recusou 8,7% de desconto pedido por {$this->vendedor->nome}", $this->frase(DescricaoAtividade::RecusouDesconto));

        $pontos = Atividade::withoutGlobalScopes()->where(fn ($q) => TipoPontoDeAtencao::DescontoRecusado->restringir($q))->pluck('description')->all();
        $this->assertSame([DescricaoAtividade::RecusouDesconto->value], $pontos);
    }

    public function test_recusar_sem_motivo_e_recusado(): void
    {
        $pedido = $this->novoPedido();
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => ' '])->assertSessionHasErrors(['motivo' => 'Escreva o motivo da recusa.']);
        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => str_repeat('a', 301)])->assertSessionHasErrors('motivo');

        $this->assertSame(Situacao::Pendente, $pedido->fresh()->situacao);
    }

    public function test_pedido_vencido_nao_se_decide(): void
    {
        $pedido = $this->novoPedido();
        $this->travel(15)->minutes();
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('erro', self::JA_DECIDIDO);

        $this->assertSame(Situacao::Vencido, $pedido->fresh()->situacao);
        $this->assertNull($pedido->fresh()->aprovador_id);
    }

    public function test_pedido_cancelado_nao_se_decide(): void
    {
        $pedido = $this->novoPedido(atributos: ['situacao' => Situacao::Cancelado]);
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('erro', self::JA_DECIDIDO);
        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => 'Nao'])->assertSessionHas('erro', self::JA_DECIDIDO);

        $this->assertSame(Situacao::Cancelado, $pedido->fresh()->situacao);
    }

    public function test_de_duas_decisoes_vale_a_primeira(): void
    {
        $pedido = $this->novoPedido();
        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');

        $this->entrarComo($this->loja['usuario']);
        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => 'Nao'])->assertSessionHas('erro', self::JA_DECIDIDO);

        $pedido->refresh();
        $this->assertSame(Situacao::Aprovado, $pedido->situacao);
        $this->assertSame($this->gerente->id, $pedido->aprovador_id);
        $this->assertNull($pedido->motivo_recusa);
    }

    /** Os dois leram o pedido ainda pendente: quem decide e o UPDATE condicional, nao o que cada um leu. */
    public function test_decisao_com_o_pedido_lido_antes_nao_desfaz_a_primeira(): void
    {
        $pedido = $this->novoPedido();
        $lidoAntes = $this->pedido($pedido->id);
        $servico = app(AprovacoesDeDesconto::class);
        $servico->aprovar($pedido, $this->gerente);

        try {
            $servico->recusar($lidoAntes, $this->loja['usuario'], 'Nao');
            $this->fail('A segunda decisao tinha de ser recusada.');
        } catch (NegocioException $e) {
            $this->assertSame(self::JA_DECIDIDO, $e->getMessage());
        }

        $pedido->refresh();
        $this->assertSame(Situacao::Aprovado, $pedido->situacao);
        $this->assertSame($this->gerente->id, $pedido->aprovador_id);
        $this->assertNull($pedido->motivo_recusa);
    }

    public function test_pedido_que_venceu_depois_de_lido_nao_se_decide(): void
    {
        $pedido = $this->novoPedido();
        $this->travel(15)->minutes();

        $this->expectExceptionMessage(self::JA_DECIDIDO);

        app(AprovacoesDeDesconto::class)->aprovar($pedido, $this->gerente);
    }

    /** Quem pediu nao entra mais no sistema: o pedido sai da fila e nao se decide. */
    public function test_pedido_de_quem_foi_inativado_suspenso_ou_excluido_sai_da_fila(): void
    {
        $casos = [
            'inativo' => fn (Usuario $u) => $u->forceFill(['ativo' => false])->saveQuietly(),
            'suspenso' => fn (Usuario $u) => $u->forceFill(['suspenso_em' => now()])->saveQuietly(),
            'excluido' => fn (Usuario $u) => $u->delete(),
        ];

        foreach ($casos as $qual => $sair) {
            $quem = $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor');
            $pedido = $this->novoPedido(de: $quem);
            $this->entrarComo($this->gerente);
            $this->assertSame(1, app(AprovacoesDeDesconto::class)->pendentesPara($this->gerente)->count(), $qual);

            $sair($quem);

            $this->assertSame(0, app(AprovacoesDeDesconto::class)->pendentesPara($this->gerente)->count(), $qual);
            $this->get(route('aprovacoes-desconto.show', $pedido->id))->assertOk()->assertDontSee(route('aprovacoes-desconto.aprovar', $pedido->id), false);
            $this->post(route('aprovacoes-desconto.aprovar', $pedido->id));
            $this->assertSame('Quem pediu este desconto não usa mais o sistema. O pedido vence sozinho.', session('erro'), $qual);
            $this->assertSame(Situacao::Pendente, $pedido->fresh()->situacao, $qual);
        }
    }

    // ── Telas ─────────────────────────────────────────────────────────────

    public function test_lista_separa_o_que_espera_do_historico(): void
    {
        $espera = $this->novoPedido();
        $outro = $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor');
        $recusado = AprovacaoDeDescontoFactory::new()->decidida(Situacao::Recusado, $this->gerente, 'Margem')->create(['solicitante_id' => $outro->id]);
        $acima = $this->novoPedido(100, 60, $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor'));
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.index'))
            ->assertOk()
            ->assertViewHas('pendentes', fn ($p) => $p->pluck('id')->all() === [$espera->id])
            ->assertViewHas('historico', fn ($h) => $h->pluck('id')->all() === [$recusado->id])
            ->assertSee($this->vendedor->nome)
            ->assertSee('8,7%')
            ->assertSee('Recusado')
            ->assertDontSee(route('aprovacoes-desconto.show', $acima->id), false);
    }

    public function test_lista_vazia_explica(): void
    {
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.index'))->assertOk()->assertSee('Nenhum pedido esperando você.')->assertSee('Nenhum pedido decidido ainda.');
    }

    public function test_historico_e_paginado(): void
    {
        AprovacaoDeDescontoFactory::new()->count(21)->decidida(Situacao::Recusado, $this->gerente, 'Margem')->create(['solicitante_id' => $this->vendedor->id]);
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.index'))->assertViewHas('historico', fn ($h) => $h->count() === 20 && $h->total() === 21);
    }

    public function test_sem_poder_de_aprovar_nao_abre_a_lista(): void
    {
        $this->entrarComo($this->vendedor);
        $this->get(route('aprovacoes-desconto.index'))->assertForbidden();

        $this->entrarComo($this->loja['usuario']);
        $this->get(route('aprovacoes-desconto.index'))->assertOk();
    }

    public function test_detalhe_mostra_o_que_e_preciso_para_decidir(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.show', $pedido->id))
            ->assertOk()
            ->assertSeeInOrder([$this->vendedor->nome, 'Cliente antiga, compra todo mes', 'Shampoo', 'Mascara'])
            ->assertSee('Maria Souza')
            ->assertSee($this->loja['empresa']->nome)
            ->assertSee('R$ 230,00')->assertSee('R$ 210,00')->assertSee('R$ 20,00')->assertSee('8,7%')
            ->assertSee('5%')
            ->assertSee('Pix')
            ->assertSee(route('aprovacoes-desconto.aprovar', $pedido->id), false)
            ->assertSee(route('aprovacoes-desconto.recusar', $pedido->id), false)
            ->assertSee('Data da venda')->assertSee('23/12/2026')->assertDontSee('data-venda-retroativa', false);
    }

    /** A data faz parte do que se aprova: venda lancada para outro dia aparece em destaque. */
    public function test_detalhe_destaca_a_venda_com_data_de_outro_dia(): void
    {
        $pedido = $this->pedidoDoVendedor($this->vendaDeProduto(['data' => '2026-11-05']));
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.show', $pedido->id))->assertOk()
            ->assertSee('data-venda-retroativa', false)->assertSee('05/11/2026')->assertSee('diferente do dia do pedido');
    }

    public function test_detalhe_de_servico_mostra_as_sessoes(): void
    {
        $pedido = $this->pedidoDoVendedor($this->vendaDeEtapas());
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.show', $pedido->id))
            ->assertOk()->assertSee('25/12/2026 às 10:00')->assertSee('01/01/2027 às 10:00')->assertSee($this->loja['usuario']->nome);
    }

    public function test_detalhe_decidido_nao_tem_botoes(): void
    {
        $pedido = AprovacaoDeDescontoFactory::new()->decidida(Situacao::Recusado, $this->gerente, 'Margem apertada')->create(['solicitante_id' => $this->vendedor->id]);
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.show', $pedido->id))
            ->assertOk()->assertSee('Margem apertada')->assertSee("Recusado por {$this->gerente->nome}")
            ->assertDontSee(route('aprovacoes-desconto.aprovar', $pedido->id), false);
    }

    public function test_recusa_com_motivo_zero_continua_sendo_recusa(): void
    {
        $pedido = AprovacaoDeDescontoFactory::new()->decidida(Situacao::Recusado, $this->gerente, '0')->create(['solicitante_id' => $this->vendedor->id]);
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.show', $pedido->id))->assertOk()
            ->assertSee("Recusado por {$this->gerente->nome}")->assertDontSee("Aprovado por {$this->gerente->nome}")
            ->assertSee('<div class="text-break mt-1">0</div>', false);
    }

    /** "por" e de quem decidiu: cancelar e vencer nao foram obra de quem aprovou. */
    public function test_historico_diz_o_que_cada_um_fez(): void
    {
        $this->gerente->forceFill(['nome' => 'Ana'])->saveQuietly();
        $frases = [
            [Situacao::Aprovado, 'por Ana'], [Situacao::Recusado, 'por Ana'], [Situacao::Usado, 'aprovado por Ana'],
            [Situacao::Cancelado, 'tinha sido aprovado por Ana'], [Situacao::Vencido, 'tinha sido aprovado por Ana'],
        ];
        $this->entrarComo($this->gerente);

        foreach ($frases as [$situacao, $frase]) {
            $pedido = AprovacaoDeDescontoFactory::new()->decidida($situacao, $this->gerente)->create(['solicitante_id' => $this->vendedor->id]);
            $html = (string) $this->get(route('aprovacoes-desconto.index'))->assertOk()->getContent();
            preg_match('#<span class="fs-12 text-muted" data-quem-decidiu>([^<]*)</span>#', $html, $achado);
            $this->assertSame($frase, trim($achado[1] ?? ''), $situacao->value);
            $pedido->delete();
        }
    }

    public function test_quebra_de_linha_no_motivo_da_recusa_conta_como_um_caractere(): void
    {
        $pedido = $this->novoPedido();
        $this->entrarComo($this->gerente);

        $this->post(route('aprovacoes-desconto.recusar', $pedido->id), ['motivo' => str_repeat('a', 149)."\r\n".str_repeat('b', 150)])->assertSessionHas('sucesso');

        $this->assertSame(300, mb_strlen((string) $pedido->fresh()->motivo_recusa));
    }

    /** Quem decidiu continua vendo o que decidiu, mesmo que o limite dele diminua depois. */
    public function test_quem_decidiu_continua_vendo_depois_de_rebaixado(): void
    {
        $pedido = AprovacaoDeDescontoFactory::new()->decidida(Situacao::Aprovado, $this->gerente)->create(['solicitante_id' => $this->vendedor->id]);
        $this->garantirRole('Gerente', $this->loja['rede'])->forceFill(['limite_desconto' => 1])->save();
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.index'))->assertViewHas('historico', fn ($h) => $h->pluck('id')->all() === [$pedido->id]);
        $this->get(route('aprovacoes-desconto.show', $pedido->id))->assertOk();
    }
}
