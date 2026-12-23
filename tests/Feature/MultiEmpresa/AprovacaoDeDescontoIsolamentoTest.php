<?php

declare(strict_types=1);

namespace Tests\Feature\MultiEmpresa;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Services\AprovacoesDeDesconto;
use Database\Factories\AprovacaoDeDescontoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/** O pedido de desconto e da unidade: fora da rede ou da unidade de quem aprova, ele nao existe (404). */
class AprovacaoDeDescontoIsolamentoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private Empresa $filial;

    private AprovacaoDeDesconto $daFilial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarLoja();
        $this->filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $vendedorDaFilial = $this->criarUsuarioComum($this->loja['rede'], $this->filial, 'Vendedor');
        $this->daFilial = AprovacaoDeDescontoFactory::new()->create(['solicitante_id' => $vendedorDaFilial->id]);
    }

    private function assertNaoExistePara(Usuario $pessoa): void
    {
        $this->get(route('aprovacoes-desconto.show', $this->daFilial->id))->assertNotFound();
        $this->post(route('aprovacoes-desconto.aprovar', $this->daFilial->id))->assertNotFound();
        $this->post(route('aprovacoes-desconto.recusar', $this->daFilial->id), ['motivo' => 'Nao'])->assertNotFound();
        $this->get(route('aprovacoes-desconto.index'))->assertOk()->assertViewHas('pendentes', fn ($p) => $p->isEmpty());
        $this->assertSame(0, app(AprovacoesDeDesconto::class)->pendentesPara($pessoa)->count());
        $this->assertSame(Situacao::Pendente, $this->daFilial->fresh()->situacao);
    }

    public function test_gerente_de_outra_unidade_nao_ve_nem_decide(): void
    {
        $this->assertSame($this->filial->id, $this->daFilial->empresa_id);
        $this->entrarComo($this->gerente);

        $this->assertNaoExistePara($this->gerente);
    }

    public function test_admin_de_outra_rede_nao_ve_nem_decide(): void
    {
        $outra = $this->criarRede('outra');
        $this->entrarComo($outra['usuario']);

        $this->assertNaoExistePara($outra['usuario']);
    }

    /** O filtro da listagem esta na matriz; o sino chamou para a filial, que tambem e dele. */
    public function test_gerente_das_duas_unidades_aprova_com_o_filtro_na_outra(): void
    {
        $this->gerente->empresas()->attach($this->filial->id, ['rede_id' => $this->loja['rede']->id]);
        $this->entrarComo($this->gerente, [$this->loja['empresa']->id, $this->filial->id]);
        session(['empresa_contexto_atual' => $this->loja['empresa']->id]);

        $this->get(route('aprovacoes-desconto.index'))->assertViewHas('pendentes', fn ($p) => $p->pluck('id')->all() === [$this->daFilial->id]);
        $this->get(route('aprovacoes-desconto.show', $this->daFilial->id))->assertOk()->assertSee('Filial');
        $this->post(route('aprovacoes-desconto.aprovar', $this->daFilial->id))->assertSessionHas('sucesso');

        $this->assertSame(Situacao::Aprovado, $this->daFilial->fresh()->situacao);
    }

    public function test_admin_da_rede_ve_todas_as_unidades(): void
    {
        $this->entrarComo($this->loja['usuario']);

        $this->get(route('aprovacoes-desconto.index'))->assertViewHas('pendentes', fn ($p) => $p->pluck('id')->all() === [$this->daFilial->id]);
    }

    /** Tirar a unidade do gerente tira o pedido dela, mesmo com o endereco na mao. */
    public function test_perder_a_unidade_tira_o_pedido(): void
    {
        $this->gerente->empresas()->attach($this->filial->id, ['rede_id' => $this->loja['rede']->id]);
        $this->entrarComo($this->gerente, [$this->loja['empresa']->id, $this->filial->id]);
        $this->get(route('aprovacoes-desconto.show', $this->daFilial->id))->assertOk();

        $this->gerente->empresas()->detach($this->filial->id);
        $this->entrarComo($this->gerente, [$this->loja['empresa']->id, $this->filial->id]);

        $this->assertNaoExistePara($this->gerente);
    }
}
