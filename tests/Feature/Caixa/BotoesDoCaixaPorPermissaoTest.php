<?php

declare(strict_types=1);

namespace Tests\Feature\Caixa;

use App\Modules\Caixa\Models\Caixa;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\CaixaFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A tela do Caixa so mostra o botao que a rota aceita.
 *
 * Abrir pede `financeiro.criar`; sangria/reforco pedem `financeiro.criar` (request) E editar o
 * caixa (`financeiro.editar`, policy); fechar e reabrir pedem `financeiro.editar`; o extrato da
 * gaveta segue a ContaPolicy (`conta.ver`). Botao sem permissao e clique que termina em erro.
 */
class BotoesDoCaixaPorPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $contexto = $this->criarRedeAutenticada();
        $this->rede = $contexto['rede'];
        $this->empresa = $contexto['empresa'];
        $this->admin = $contexto['usuario'];
    }

    /** @param list<string> $permissoes */
    private function entrarComPermissoes(array $permissoes): Usuario
    {
        $this->garantirRole('Caixa Teste', $this->rede)->syncPermissions($permissoes);
        $usuario = $this->criarUsuarioComum($this->rede, $this->empresa, 'Caixa Teste');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->empresa->id]]);

        return $usuario;
    }

    private function caixaDeHoje(bool $aberto = true): Caixa
    {
        $fabrica = CaixaFactory::new();

        return ($aberto ? $fabrica->aberto() : $fabrica->fechado())->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'usuario_id' => $this->admin->id,
            'data' => today()->toDateString(),
        ]);
    }

    private function telaDoCaixa(): TestResponse
    {
        return $this->get(route('caixas.index'))->assertOk();
    }

    public function test_quem_so_ve_o_financeiro_nao_ve_sangria_reforco_nem_fechar(): void
    {
        $caixa = $this->caixaDeHoje();
        $this->entrarComPermissoes(['financeiro.ver']);

        $this->telaDoCaixa()
            ->assertSee('Fechamento da gaveta')
            ->assertDontSee('id="btn-sangria"', false)
            ->assertDontSee('id="btn-reforco"', false)
            ->assertDontSee('id="btn-fechar"', false)
            ->assertDontSee(route('caixas.sangria', $caixa))
            ->assertDontSee(route('caixas.reforco', $caixa))
            ->assertDontSee(route('caixas.fechar', $caixa));
    }

    public function test_sangria_e_reforco_exigem_criar_e_editar_no_financeiro(): void
    {
        $caixa = $this->caixaDeHoje();
        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.criar']);

        // So `financeiro.criar`: o request aceitaria, mas a policy do caixa recusaria.
        $this->telaDoCaixa()
            ->assertDontSee('id="btn-sangria"', false)
            ->assertDontSee('id="btn-reforco"', false)
            ->assertDontSee(route('caixas.sangria', $caixa));
    }

    public function test_quem_edita_o_financeiro_ve_fechar_mas_nao_sangria(): void
    {
        $caixa = $this->caixaDeHoje();
        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.editar']);

        $this->telaDoCaixa()
            ->assertSee('id="btn-fechar"', false)
            ->assertSee(route('caixas.fechar', $caixa))
            ->assertDontSee('id="btn-sangria"', false)
            ->assertDontSee('id="btn-reforco"', false);
    }

    public function test_quem_cria_e_edita_o_financeiro_ve_todos_os_botoes_do_caixa_aberto(): void
    {
        $caixa = $this->caixaDeHoje();
        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.criar', 'financeiro.editar']);

        $this->telaDoCaixa()
            ->assertSee('id="btn-sangria"', false)
            ->assertSee('id="btn-reforco"', false)
            ->assertSee('id="btn-fechar"', false)
            ->assertSee(route('caixas.sangria', $caixa))
            ->assertSee(route('caixas.reforco', $caixa))
            ->assertSee(route('caixas.fechar', $caixa));
    }

    public function test_extrato_da_gaveta_so_aparece_com_permissao_de_ver_contas(): void
    {
        $caixa = $this->caixaDeHoje();
        $this->entrarComPermissoes(['financeiro.ver']);

        $this->telaDoCaixa()
            ->assertDontSee('Extrato da conta Caixa')
            ->assertDontSee(route('contas.extrato', $caixa->conta_id));

        $this->entrarComPermissoes(['financeiro.ver', 'conta.ver']);

        $this->telaDoCaixa()
            ->assertSee('Extrato da conta Caixa')
            ->assertSee(route('contas.extrato', $caixa->conta_id));
    }

    public function test_ver_por_periodo_aparece_para_quem_ve_o_financeiro(): void
    {
        $this->entrarComPermissoes(['financeiro.ver']);

        $this->telaDoCaixa()
            ->assertSee('Ver por período')
            ->assertSee(route('caixas.recebimentos'));
    }

    public function test_reabrir_caixa_fechado_exige_editar_no_financeiro(): void
    {
        $caixa = $this->caixaDeHoje(aberto: false);
        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.criar']);

        $this->telaDoCaixa()
            ->assertSee('Contagem do fechamento')
            ->assertDontSee('id="btn-reabrir"', false)
            ->assertDontSee(route('caixas.reabrir', $caixa));

        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.editar']);

        $this->telaDoCaixa()
            ->assertSee('id="btn-reabrir"', false)
            ->assertSee(route('caixas.reabrir', $caixa));
    }

    public function test_abrir_caixa_exige_criar_no_financeiro(): void
    {
        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.editar']);

        $this->telaDoCaixa()
            ->assertDontSee('id="btn-abrir"', false)
            ->assertDontSee('id="form-abrir"', false);

        $this->entrarComPermissoes(['financeiro.ver', 'financeiro.criar']);

        $this->telaDoCaixa()
            ->assertSee('id="btn-abrir"', false)
            ->assertSee('id="form-abrir"', false);
    }

    public function test_admin_ve_todos_os_botoes_do_caixa_aberto(): void
    {
        $caixa = $this->caixaDeHoje();

        $this->telaDoCaixa()
            ->assertSee('id="btn-sangria"', false)
            ->assertSee('id="btn-reforco"', false)
            ->assertSee('id="btn-fechar"', false)
            ->assertSee('Extrato da conta Caixa')
            ->assertSee('Ver por período')
            ->assertSee(route('contas.extrato', $caixa->conta_id));
    }
}
