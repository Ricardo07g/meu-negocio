<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Scopes\PerfilDaRedeScope;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Limite de desconto no perfil (spec 2026-12-22, secao 9): so o Admin de sistema o define. Quem
 * edita perfis sem ser Admin continua mexendo em nome e permissoes, mas nao no limite — senao
 * daria a si mesmo (ou ao colega) o poder de dar desconto.
 */
class LimiteDeDescontoNoPerfilTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private PerfilAcesso $vendedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRedeAutenticada();
        $this->vendedor = $this->garantirRole('Vendedor', $this->ctx['rede']);
        $this->vendedor->syncPermissions(['agendamento.criar']);
    }

    private function supervisor(): Usuario
    {
        $this->garantirRole('Supervisor', $this->ctx['rede'])
            ->syncPermissions(['papel.ver', 'papel.criar', 'papel.editar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $usuario = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Supervisor');
        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);

        return $usuario;
    }

    public function test_admin_define_o_limite(): void
    {
        $this->put(route('perfis-acesso.update', $this->vendedor), [
            'name' => 'Vendedor',
            'permissoes' => ['agendamento.criar'],
            'limite_desconto' => '7.5',
        ])->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(7.5, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_admin_cria_perfil_com_limite(): void
    {
        $this->post(route('perfis-acesso.store'), [
            'name' => 'Gerente',
            'permissoes' => ['agendamento.criar'],
            'limite_desconto' => '10',
        ])->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(10.0, PerfilAcesso::daRede($this->ctx['rede']->id, 'Gerente')->limite_desconto);
    }

    public function test_perfil_criado_sem_informar_o_limite_nasce_com_zero(): void
    {
        $this->post(route('perfis-acesso.store'), ['name' => 'Caixa', 'permissoes' => []])
            ->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(0.0, PerfilAcesso::daRede($this->ctx['rede']->id, 'Caixa')->limite_desconto);
    }

    public function test_editar_sem_mandar_o_limite_nao_zera_o_que_existe(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 5])->save();

        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'permissoes' => []])
            ->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(5.0, $this->vendedor->fresh()->limite_desconto);
    }

    /** Apagar o numero e salvar e zerar o limite (o campo foi enviado vazio), nao "nao mexer". */
    public function test_admin_apaga_o_limite_e_ele_vira_zero(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 10])->save();

        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'permissoes' => [], 'limite_desconto' => ''])
            ->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(0.0, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_nao_admin_que_manda_o_limite_vazio_e_recusado(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 10])->save();
        $this->supervisor();

        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'permissoes' => [], 'limite_desconto' => ''])
            ->assertForbidden();

        $this->assertSame(10.0, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_nao_admin_com_papel_editar_nao_muda_o_limite(): void
    {
        $this->supervisor();

        $this->put(route('perfis-acesso.update', $this->vendedor), [
            'name' => 'Vendedor',
            'permissoes' => ['agendamento.criar'],
            'limite_desconto' => '50',
        ])->assertForbidden();

        $this->assertSame(0.0, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_nao_admin_edita_o_nome_sem_mexer_no_limite(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 5])->save();
        $this->supervisor();

        $this->put(route('perfis-acesso.update', $this->vendedor), [
            'name' => 'Vendas',
            'permissoes' => ['agendamento.criar'],
        ])->assertRedirect(route('perfis-acesso.index'));

        $perfil = $this->vendedor->fresh();
        $this->assertSame('Vendas', $perfil->name);
        $this->assertSame(5.0, $perfil->limite_desconto);
    }

    public function test_nao_admin_que_reenvia_o_mesmo_limite_passa(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 5])->save();
        $this->supervisor();

        $this->put(route('perfis-acesso.update', $this->vendedor), [
            'name' => 'Vendedor',
            'permissoes' => ['agendamento.criar'],
            'limite_desconto' => '5.00',
        ])->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(5.0, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_nao_admin_nao_cria_perfil_com_limite(): void
    {
        $this->supervisor();

        $this->post(route('perfis-acesso.store'), [
            'name' => 'Gerente',
            'permissoes' => [],
            'limite_desconto' => '10',
        ])->assertForbidden();

        $this->assertFalse(PerfilAcesso::withoutGlobalScope(PerfilDaRedeScope::class)->where('name', 'Gerente')->exists());
    }

    public function test_nao_admin_cria_perfil_com_limite_zero(): void
    {
        $this->supervisor();

        $this->post(route('perfis-acesso.store'), ['name' => 'Caixa', 'permissoes' => [], 'limite_desconto' => '0'])
            ->assertRedirect(route('perfis-acesso.index'));

        $this->assertSame(0.0, PerfilAcesso::daRede($this->ctx['rede']->id, 'Caixa')->limite_desconto);
    }

    public function test_limite_acima_de_100_e_recusado(): void
    {
        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'limite_desconto' => '100.01'])
            ->assertSessionHasErrors('limite_desconto');

        $this->assertSame(0.0, $this->vendedor->fresh()->limite_desconto);
    }

    public function test_limite_negativo_e_recusado(): void
    {
        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'limite_desconto' => '-1'])
            ->assertSessionHasErrors('limite_desconto');
    }

    public function test_limite_que_nao_e_numero_e_recusado(): void
    {
        $this->put(route('perfis-acesso.update', $this->vendedor), ['name' => 'Vendedor', 'limite_desconto' => 'dez'])
            ->assertSessionHasErrors('limite_desconto');
    }

    public function test_mudanca_de_limite_vai_para_a_trilha(): void
    {
        $this->put(route('perfis-acesso.update', $this->vendedor), [
            'name' => 'Vendedor',
            'permissoes' => ['agendamento.criar'],
            'limite_desconto' => '10',
        ])->assertRedirect(route('perfis-acesso.index'));

        $atividade = Atividade::withoutGlobalScopes()->where('rede_id', $this->ctx['rede']->id)->latest('id')->firstOrFail();
        $this->assertEquals(['antes' => 0, 'depois' => 10], $atividade->properties['limite_desconto']);

        $linha = app(Narrador::class)->narrar(collect([$atividade]), (int) $this->ctx['rede']->id)->sole();
        $mudancas = collect($linha->mudancas)->mapWithKeys(fn ($m) => [$m->campo => [$m->antes, $m->depois]])->all();
        $this->assertSame(['0%', '10%'], $mudancas['Limite de desconto']);
    }

    public function test_rede_a_nao_altera_limite_da_rede_b(): void
    {
        // Perfil de outra rede so nasce sem ninguem logado (o model recusa criar fora da rede).
        auth()->logout();
        $outra = $this->criarRede('outra');
        $perfilDaOutra = $this->garantirRole('Vendedor', $outra['rede']);
        $this->actingAs($this->ctx['usuario']);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);

        $this->put(route('perfis-acesso.update', $perfilDaOutra->id), ['name' => 'Vendedor', 'limite_desconto' => '30'])
            ->assertNotFound();

        $this->assertSame(0.0, $perfilDaOutra->fresh()->limite_desconto);
    }

    public function test_formulario_do_admin_tem_o_campo_editavel(): void
    {
        $this->get(route('perfis-acesso.edit', $this->vendedor))
            ->assertOk()
            ->assertSee('name="limite_desconto"', false)
            ->assertDontSee('data-limite-somente-leitura', false);
    }

    public function test_formulario_do_nao_admin_mostra_o_limite_sem_deixar_mudar(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 5])->save();
        $this->supervisor();

        $this->get(route('perfis-acesso.edit', $this->vendedor))
            ->assertOk()
            ->assertSee('data-limite-somente-leitura', false)
            ->assertDontSee('name="limite_desconto"', false)
            ->assertSee('Só um administrador muda o limite de desconto.');
    }

    public function test_listagem_mostra_o_limite_de_quem_tem(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 7.5])->save();
        $this->garantirRole('Caixa', $this->ctx['rede']);

        $this->get(route('perfis-acesso.index'))
            ->assertOk()
            ->assertSee('Desconto até 7,5%')
            ->assertDontSee('Desconto até 0%');
    }

    public function test_detalhe_mostra_o_limite(): void
    {
        $this->vendedor->forceFill(['limite_desconto' => 7.5])->save();

        $this->get(route('perfis-acesso.show', $this->vendedor))
            ->assertOk()
            ->assertSee('Limite de desconto')
            ->assertSee('7,5%');
    }
}
