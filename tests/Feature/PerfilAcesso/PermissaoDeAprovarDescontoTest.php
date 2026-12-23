<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A permissao `desconto.aprovar` da poder sobre dinheiro, como o limite: so o Admin de sistema a
 * concede ou a retira de um perfil (spec 2026-12-22, secao 9). Quem edita perfis sem ser Admin
 * continua mexendo no resto, e o perfil que ja aprova nao perde a permissao no caminho.
 */
class PermissaoDeAprovarDescontoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private PerfilAcesso $gerente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRedeAutenticada();
        $this->gerente = $this->garantirRole('Gerente', $this->ctx['rede']);
        $this->gerente->syncPermissions(['agendamento.criar']);
    }

    private function entrarComoSupervisor(): void
    {
        $this->garantirRole('Supervisor', $this->ctx['rede'])
            ->syncPermissions(['papel.ver', 'papel.criar', 'papel.editar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Supervisor'));
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
    }

    /** @return list<string> */
    private function permissoesDoGerente(): array
    {
        return PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->findOrFail($this->gerente->id)
            ->permissions()->pluck('name')->sort()->values()->all();
    }

    public function test_admin_de_sistema_nasce_com_a_permissao(): void
    {
        $this->assertTrue($this->ctx['usuario']->can('desconto.aprovar'));
    }

    public function test_admin_concede_a_permissao(): void
    {
        $this->put(route('perfis-acesso.update', $this->gerente), [
            'name' => 'Gerente',
            'permissoes' => ['agendamento.criar', 'desconto.aprovar'],
            'limite_desconto' => '10',
        ])->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(['agendamento.criar', 'desconto.aprovar'], $this->permissoesDoGerente());
        $this->assertTrue($this->gerente->fresh()->aprovaDesconto());
    }

    public function test_nao_admin_nao_concede(): void
    {
        $this->entrarComoSupervisor();

        $this->put(route('perfis-acesso.update', $this->gerente), [
            'name' => 'Outro nome',
            'permissoes' => ['agendamento.criar', 'desconto.aprovar'],
        ])->assertForbidden();

        $this->assertSame(['agendamento.criar'], $this->permissoesDoGerente());
        $this->assertSame('Gerente', $this->gerente->fresh()->name);
    }

    public function test_nao_admin_nao_retira(): void
    {
        $this->gerente->syncPermissions(['agendamento.criar', 'desconto.aprovar']);
        $this->entrarComoSupervisor();

        $this->put(route('perfis-acesso.update', $this->gerente), [
            'name' => 'Gerente',
            'permissoes' => ['agendamento.criar'],
        ])->assertForbidden();

        $this->assertSame(['agendamento.criar', 'desconto.aprovar'], $this->permissoesDoGerente());
    }

    public function test_nao_admin_nao_cria_perfil_com_a_permissao(): void
    {
        $this->entrarComoSupervisor();

        $this->post(route('perfis-acesso.store'), [
            'name' => 'Atalho',
            'permissoes' => ['desconto.aprovar'],
        ])->assertForbidden();

        $this->assertDatabaseMissing('roles', ['name' => 'Atalho']);
    }

    public function test_nao_admin_edita_o_nome_de_perfil_que_aprova(): void
    {
        $this->gerente->syncPermissions(['agendamento.criar', 'desconto.aprovar']);
        $this->entrarComoSupervisor();

        $this->put(route('perfis-acesso.update', $this->gerente), [
            'name' => 'Gerente de loja',
            'permissoes' => ['cliente.ver', 'desconto.aprovar'],
        ])->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame('Gerente de loja', $this->gerente->fresh()->name);
        $this->assertSame(['cliente.ver', 'desconto.aprovar'], $this->permissoesDoGerente());
    }

    public function test_formulario_do_admin_tem_a_caixa_livre(): void
    {
        $this->get(route('perfis-acesso.edit', $this->gerente))
            ->assertOk()
            ->assertSee('Aprovação de desconto')
            ->assertSee('data-aprovar-desconto', false)
            ->assertSee('O limite de desconto está em 0%', false)
            ->assertDontSee('Só um administrador muda quem aprova desconto.');
    }

    public function test_formulario_do_nao_admin_trava_a_caixa_e_reenvia_a_permissao(): void
    {
        $this->gerente->syncPermissions(['desconto.aprovar']);
        $this->entrarComoSupervisor();

        $html = $this->get(route('perfis-acesso.edit', $this->gerente))
            ->assertOk()
            ->assertSee('Só um administrador muda quem aprova desconto.')
            ->assertSee('<input type="hidden" name="permissoes[]" value="desconto.aprovar">', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*value="desconto\.aprovar"[^>]*data-aprovar-desconto[^>]*disabled/s', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="master-desconto"[^>]*disabled/s', $html);
    }

    public function test_formulario_do_nao_admin_nao_reenvia_permissao_que_o_perfil_nao_tem(): void
    {
        $this->entrarComoSupervisor();

        $this->get(route('perfis-acesso.edit', $this->gerente))
            ->assertOk()
            ->assertDontSee('<input type="hidden" name="permissoes[]" value="desconto.aprovar">', false);
    }

    public function test_listagem_mostra_quem_aprova_e_so_o_limite_de_quem_tem(): void
    {
        $this->gerente->syncPermissions(['desconto.aprovar']);

        $this->get(route('perfis-acesso.index'))
            ->assertOk()
            ->assertSee('Aprova desconto')
            ->assertDontSee('Desconto até');
    }

    public function test_mudanca_vai_para_a_trilha(): void
    {
        $this->put(route('perfis-acesso.update', $this->gerente), [
            'name' => 'Gerente',
            'permissoes' => ['agendamento.criar', 'desconto.aprovar'],
        ])->assertRedirect();

        $linha = Atividade::where('description', 'Alterou o perfil de acesso')->latest('id')->firstOrFail();

        $this->assertSame(['desconto.aprovar'], $linha->properties['permissoes_adicionadas']);
    }
}
