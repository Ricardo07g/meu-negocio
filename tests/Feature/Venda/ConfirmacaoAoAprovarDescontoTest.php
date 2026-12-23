<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Testing\TestResponse;
use Tests\Concerns\{LigaConfirmacao, PedeDesconto};
use Tests\TestCase;

/**
 * Aprovar um desconto pode pedir "Confirme que e voce" se a rede marcar a parte (ADR-0038 e
 * ADR-0040). Nasce desmarcada, inclusive em quem ja usava o item. Recusar nunca pede.
 */
class ConfirmacaoAoAprovarDescontoTest extends TestCase
{
    use LigaConfirmacao;
    use PedeDesconto;
    use RefreshDatabase;

    private const MIGRATION = 'app/Modules/Tenant/Migrations/2026_12_24_100002_add_confirmacao_descontos_to_redes_table.php';

    private AprovacaoDeDesconto $pedido;

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarLoja();
        $this->pedido = $this->pedidoDoVendedor();
        $this->entrarComo($this->gerente);
    }

    private function aprovar(): TestResponse
    {
        return $this->post(route('aprovacoes-desconto.aprovar', $this->pedido->id));
    }

    private function assertSituacao(Situacao $esperada): void
    {
        $this->assertSame($esperada, $this->pedido->refresh()->situacao);
    }

    public function test_item_desligado_nao_pede(): void
    {
        $this->loja['rede']->forceFill(['confirmacao_ligada' => false, 'confirmacao_descontos' => true])->save();

        $this->aprovar()->assertRedirect(route('aprovacoes-desconto.index'));

        $this->assertSituacao(Situacao::Aprovado);
    }

    public function test_item_ligado_sem_a_parte_nao_pede(): void
    {
        $this->ligarConfirmacao($this->loja['rede'], [ParteDaConfirmacao::Exportacoes, ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->aprovar()->assertRedirect(route('aprovacoes-desconto.index'));

        $this->assertSituacao(Situacao::Aprovado);
    }

    public function test_com_a_parte_marcada_pede_e_confirmado_aprova(): void
    {
        $this->ligarConfirmacao($this->loja['rede'], [ParteDaConfirmacao::AprovacaoDeDesconto]);

        $this->aprovar()->assertRedirect(route('identidade.confirmar'));
        $this->assertSituacao(Situacao::Pendente);

        session([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp, ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR => 'senha']);

        $this->aprovar()->assertRedirect(route('aprovacoes-desconto.index'));
        $this->assertSituacao(Situacao::Aprovado);
    }

    public function test_so_o_codigo_sem_2fa_explica_como_configurar(): void
    {
        $this->ligarConfirmacao($this->loja['rede'], [ParteDaConfirmacao::AprovacaoDeDesconto], MetodoDeConfirmacao::SoCodigo);

        $this->aprovar()->assertRedirect(route('seguranca.exige-2fa'));

        $this->assertSituacao(Situacao::Pendente);
    }

    public function test_recusar_nunca_pede(): void
    {
        $this->ligarConfirmacao($this->loja['rede']);

        $this->post(route('aprovacoes-desconto.recusar', $this->pedido->id), ['motivo' => 'Margem apertada'])
            ->assertRedirect(route('aprovacoes-desconto.index'));

        $this->assertSituacao(Situacao::Recusado);
    }

    public function test_so_o_formulario_de_aprovar_abre_a_janela(): void
    {
        $html = (string) $this->get(route('aprovacoes-desconto.show', $this->pedido->id))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<form action="'.preg_quote(route('aprovacoes-desconto.aprovar', $this->pedido->id), '#').'"[^>]*data-confirmar-identidade="descontos"#', $html);
        $this->assertSame(1, substr_count($html, 'data-confirmar-identidade'));
    }

    public function test_rede_que_ja_usava_o_item_continua_sem_a_parte(): void
    {
        $this->ligarConfirmacao($this->loja['rede']);
        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('redes', 'confirmacao_descontos'));
        $migration->up();

        $rede = DB::table('redes')->find($this->loja['rede']->id);
        $this->assertTrue((bool) $rede->confirmacao_ligada);
        $this->assertTrue((bool) $rede->confirmacao_perfis);
        $this->assertFalse((bool) $rede->confirmacao_descontos);
    }
}
