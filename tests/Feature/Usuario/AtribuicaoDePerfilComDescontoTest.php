<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Perfil com limite de desconto da poder sobre dinheiro: so o Admin de sistema o da, troca ou
 * tira de alguem (spec 2026-12-22, secao 9). Sem isso, quem tem `usuario.editar` se daria um
 * perfil com limite maior — ou tiraria o do colega. Editar o colega sem trocar o perfil segue.
 */
class AtribuicaoDePerfilComDescontoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private Usuario $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRede('desconto');

        $this->garantirRole('Supervisor', $this->ctx['rede'])
            ->syncPermissions(['usuario.ver', 'usuario.criar', 'usuario.editar']);
        $this->garantirRole('Recepcao', $this->ctx['rede'])->syncPermissions(['cliente.ver']);
        $this->garantirRole('Gerente', $this->ctx['rede'])->forceFill(['limite_desconto' => 10])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->supervisor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Supervisor');
    }

    private function logarComo(Usuario $usuario): void
    {
        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
    }

    /** @return array<string, mixed> */
    private function dadosDe(Usuario $usuario, array $extra = []): array
    {
        return $extra + [
            'nome' => $usuario->nome,
            'email' => $usuario->email,
            'empresas' => [$this->ctx['empresa']->id],
        ];
    }

    /** @return array<string, mixed> */
    private function novoUsuario(string $papel): array
    {
        return [
            'nome' => 'Funcionario Novo',
            'email' => 'novo'.random_int(1, 999_999).'@teste.com',
            'password' => 'senha-forte-123',
            'papel' => $papel,
            'empresas' => [$this->ctx['empresa']->id],
        ];
    }

    public function test_nao_admin_nao_atribui_perfil_com_limite_ao_criar(): void
    {
        $this->logarComo($this->supervisor);
        $dados = $this->novoUsuario('Gerente');

        $this->post(route('usuarios.store'), $dados)->assertForbidden();

        $this->assertNull(Usuario::withoutGlobalScopes()->where('email', $dados['email'])->first());
    }

    public function test_nao_admin_atribui_perfil_sem_limite_ao_criar(): void
    {
        $this->logarComo($this->supervisor);
        $dados = $this->novoUsuario('Recepcao');

        $this->post(route('usuarios.store'), $dados)->assertRedirect(route('usuarios.index'));

        $this->assertTrue(Usuario::where('email', $dados['email'])->firstOrFail()->hasRole('Recepcao'));
    }

    public function test_nao_admin_nao_troca_o_proprio_perfil_por_um_com_limite(): void
    {
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $this->supervisor), $this->dadosDe($this->supervisor, ['papel' => 'Gerente']))
            ->assertForbidden();

        $this->assertFalse($this->supervisor->fresh()->hasRole('Gerente'));
    }

    public function test_nao_admin_nao_da_perfil_com_limite_a_colega(): void
    {
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Gerente']))
            ->assertForbidden();

        $this->assertTrue($colega->fresh()->hasRole('Recepcao'));
    }

    public function test_nao_admin_nao_tira_perfil_com_limite_de_colega(): void
    {
        $gerente = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Gerente');
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $gerente), $this->dadosDe($gerente, ['papel' => 'Recepcao']))
            ->assertForbidden();

        $this->assertTrue($gerente->fresh()->hasRole('Gerente'));
    }

    public function test_nao_admin_edita_colega_com_limite_sem_trocar_o_perfil(): void
    {
        $gerente = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Gerente');
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $gerente), $this->dadosDe($gerente, ['nome' => 'Nome Novo', 'papel' => 'Gerente']))
            ->assertRedirect(route('usuarios.index'));

        $this->assertSame('Nome Novo', $gerente->fresh()->nome);
        $this->assertTrue($gerente->fresh()->hasRole('Gerente'));
    }

    public function test_nao_admin_troca_perfil_sem_limite_por_outro_sem_limite(): void
    {
        $this->garantirRole('Caixa', $this->ctx['rede']);
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Caixa']))
            ->assertRedirect(route('usuarios.index'));

        $this->assertTrue($colega->fresh()->hasRole('Caixa'));
    }

    public function test_admin_atribui_perfil_com_limite(): void
    {
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->logarComo($this->ctx['usuario']);

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Gerente']))
            ->assertRedirect(route('usuarios.index'));

        $this->assertTrue($colega->fresh()->hasRole('Gerente'));
    }

    public function test_formulario_do_nao_admin_nao_oferece_perfil_com_limite(): void
    {
        $this->logarComo($this->supervisor);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertSee('<option value="Recepcao"', false)
            ->assertDontSee('<option value="Gerente"', false);
    }

    public function test_formulario_do_nao_admin_trava_o_perfil_de_quem_tem_limite(): void
    {
        $gerente = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Gerente');
        $this->logarComo($this->supervisor);

        $this->get(route('usuarios.edit', $gerente))
            ->assertOk()
            ->assertSee('data-papel-travado', false)
            ->assertSee('<input type="hidden" name="papel" value="Gerente">', false)
            ->assertSee('Somente um administrador dá ou tira perfil que dá ou aprova desconto.');
    }

    public function test_formulario_do_admin_oferece_perfil_com_limite(): void
    {
        $this->logarComo($this->ctx['usuario']);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertSee('<option value="Gerente"', false);
    }

    // ── Perfil que so APROVA (limite 0% + desconto.aprovar) tambem da poder ──────

    private function perfilQueSoAprova(): void
    {
        $this->garantirRole('Aprovador', $this->ctx['rede'])->syncPermissions(['desconto.aprovar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_nao_admin_nao_atribui_perfil_que_aprova_ao_criar(): void
    {
        $this->perfilQueSoAprova();
        $this->logarComo($this->supervisor);

        $this->post(route('usuarios.store'), $this->novoUsuario('Aprovador'))->assertForbidden();

        $this->assertDatabaseMissing('usuarios', ['nome' => 'Funcionario Novo']);
    }

    public function test_nao_admin_nao_da_perfil_que_aprova_a_si_nem_a_colega(): void
    {
        $this->perfilQueSoAprova();
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->logarComo($this->supervisor);

        foreach ([$this->supervisor, $colega] as $alvo) {
            $this->put(route('usuarios.update', $alvo), $this->dadosDe($alvo, ['papel' => 'Aprovador']))->assertForbidden();
            $this->assertFalse($alvo->fresh()->hasRole('Aprovador'));
        }
    }

    public function test_nao_admin_nao_tira_perfil_que_aprova_mas_edita_o_resto(): void
    {
        $this->perfilQueSoAprova();
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Aprovador');
        $this->logarComo($this->supervisor);

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Recepcao']))->assertForbidden();
        $this->assertTrue($colega->fresh()->hasRole('Aprovador'));

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Aprovador', 'nome' => 'Nome Novo']))
            ->assertRedirect(route('usuarios.index'));
        $this->assertSame('Nome Novo', $colega->fresh()->nome);
        $this->assertTrue($colega->fresh()->hasRole('Aprovador'));
    }

    public function test_formulario_do_nao_admin_nao_oferece_perfil_que_aprova(): void
    {
        $this->perfilQueSoAprova();
        $this->logarComo($this->supervisor);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertSee('<option value="Recepcao"', false)
            ->assertDontSee('<option value="Aprovador"', false);
    }

    public function test_admin_atribui_perfil_que_aprova(): void
    {
        $this->perfilQueSoAprova();
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->logarComo($this->ctx['usuario']);

        $this->put(route('usuarios.update', $colega), $this->dadosDe($colega, ['papel' => 'Aprovador']))
            ->assertRedirect(route('usuarios.index'));

        $this->assertTrue($colega->fresh()->hasRole('Aprovador'));
    }
}
