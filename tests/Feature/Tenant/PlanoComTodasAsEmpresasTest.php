<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant;

use App\Enums\{StatusParcela, TipoConta};
use App\Modules\Conta\Models\Conta;
use App\Modules\Despesa\Models\Despesa;
use App\Modules\Pagamento\Models\ParcelaPagamento;
use App\Modules\Tenant\Models\{Empresa, Plano};
use Database\Factories\{PagamentoFactory, ParcelaPagamentoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Com "Todas as empresas" nao ha "a" unidade (ADR-0013). Antes, decidia a unidade padrao do
 * usuario: quem tinha a matriz no Gratis e pagava o Pro na filial perdia o financeiro inteiro
 * na visao padrao do Admin. Agora vale o plano mais completo da selecao para navegar e
 * consultar — e gravar continua preso a licenca da unidade que recebe o registro.
 */
class PlanoComTodasAsEmpresasTest extends TestCase
{
    use RefreshDatabase;

    private array $contexto;

    private Empresa $filialPro;

    protected function setUp(): void
    {
        parent::setUp();

        // Unidade padrao do Admin no Gratis; a filial no Pro.
        $this->contexto = $this->criarRede(planoSlug: Plano::GRATIS);
        $this->filialPro = $this->criarEmpresaExtra($this->contexto['rede']->id, 'Filial Pro');
        $this->actingAs($this->contexto['usuario']);
        session(['empresas_atuais' => [$this->contexto['empresa']->id, $this->filialPro->id]]);
    }

    private function parcelaDa(Empresa $empresa): ParcelaPagamento
    {
        $base = ['rede_id' => $this->contexto['rede']->id, 'empresa_id' => $empresa->id];
        $pagamento = PagamentoFactory::new()->create($base);

        return ParcelaPagamentoFactory::new()->pendente()->create($base + ['pagamento_id' => $pagamento->id]);
    }

    public function test_com_todas_as_empresas_o_financeiro_da_filial_pro_aparece(): void
    {
        // A tela do financeiro passa a operar na unidade licenciada, com aviso.
        $this->get(route('pagamentos.index'))
            ->assertOk()
            ->assertSee('Mostrando Filial Pro');
        $this->assertSame($this->filialPro->id, session('empresa_contexto_atual'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Contas a Receber')
            ->assertSee(route('pagamentos.index'), false);
    }

    public function test_com_a_unidade_do_gratis_escolhida_o_financeiro_continua_fechado(): void
    {
        session(['empresa_contexto_atual' => $this->contexto['empresa']->id]);

        $this->get(route('pagamentos.index'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('erro');
    }

    public function test_com_todas_nao_grava_na_unidade_do_gratis(): void
    {
        $parcela = $this->parcelaDa($this->contexto['empresa']);

        $this->patch(route('parcelas-pagamento.cancelar', $parcela), ['motivo' => 'teste'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('erro');

        $this->assertSame(StatusParcela::Pendente, $parcela->refresh()->status, 'A licença da filial não vale para a unidade do Grátis.');
    }

    public function test_com_todas_grava_na_unidade_do_pro(): void
    {
        $parcela = $this->parcelaDa($this->filialPro);

        $this->patch(route('parcelas-pagamento.cancelar', $parcela), ['motivo' => 'teste'])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatusParcela::Cancelado, $parcela->refresh()->status);
    }

    public function test_com_todas_criar_conta_cai_na_unidade_licenciada(): void
    {
        $this->post(route('contas.store'), ['nome' => 'Banco da filial', 'tipo' => TipoConta::Banco->value])
            ->assertSessionHasNoErrors();

        $conta = Conta::withoutGlobalScopes()->where('nome', 'Banco da filial')->firstOrFail();
        $this->assertSame($this->filialPro->id, (int) $conta->empresa_id, 'A unidade padrão (Grátis) não recebe a conta.');
    }

    public function test_com_todas_o_caixa_abre_na_unidade_licenciada(): void
    {
        $this->get(route('caixas.index'))->assertOk();

        $this->assertSame($this->filialPro->id, session('empresa_contexto_atual'));
    }

    public function test_com_todas_nao_abre_registro_da_unidade_do_gratis_por_link_direto(): void
    {
        $parcela = $this->parcelaDa($this->contexto['empresa']);

        $this->get(route('pagamentos.recibo', $parcela->pagamento_id))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('erro');
    }

    public function test_unidade_fora_das_do_usuario_no_formulario_e_recusada(): void
    {
        $outraRede = $this->criarRede('vizinha');

        $this->post(route('despesas.store'), [
            'empresa_id' => $outraRede['empresa']->id,
            'nome' => 'Aluguel',
        ])->assertRedirect(route('dashboard'))->assertSessionHas('erro');

        $this->assertSame(0, Despesa::withoutGlobalScopes()->where('nome', 'Aluguel')->count());
    }

    public function test_formulario_com_a_unidade_do_gratis_e_recusado(): void
    {
        $this->post(route('despesas.store'), [
            'empresa_id' => $this->contexto['empresa']->id,
            'nome' => 'Aluguel',
        ])->assertRedirect(route('dashboard'))->assertSessionHas('erro');
    }
}
