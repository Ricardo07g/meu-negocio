<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Alcada sobre o perfil Admin: so um Admin atribui o perfil Admin (ao criar ou ao
 * editar), altera o perfil de quem ja e Admin e edita ou exclui um Admin. Quem tem
 * `usuario.*` sem ser Admin continua gerindo os colegas da propria unidade.
 */
class AlcadaSobreAdminTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private Usuario $gerente;

    private Usuario $recepcionista;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRede('alcada');

        $this->garantirRole('Gerente', $this->ctx['rede'])
            ->syncPermissions(['usuario.ver', 'usuario.criar', 'usuario.editar', 'usuario.excluir']);
        $this->garantirRole('Recepcao', $this->ctx['rede'])->syncPermissions(['cliente.ver']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->gerente = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Gerente');
        $this->recepcionista = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
    }

    private function logarComo(Usuario $usuario): void
    {
        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
    }

    /** O Admin da rede (criado com a rede, empresa default = a unidade do gerente). */
    private function admin(): Usuario
    {
        return $this->ctx['usuario'];
    }

    private function outroAdmin(): Usuario
    {
        return $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], PerfilAcesso::ADMIN);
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

    // ── Recusas: quem nao e Admin ──────────────────────────────────────────

    public function test_nao_admin_nao_cria_usuario_admin(): void
    {
        $this->logarComo($this->gerente);
        $dados = $this->novoUsuario(PerfilAcesso::ADMIN);

        $this->post(route('usuarios.store'), $dados)->assertForbidden();

        $this->assertNull(Usuario::withoutGlobalScopes()->where('email', $dados['email'])->first());
    }

    public function test_nao_admin_nao_se_promove_a_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->put(route('usuarios.update', $this->gerente), $this->dadosDe($this->gerente, ['papel' => PerfilAcesso::ADMIN]))
            ->assertForbidden();

        $this->assertFalse($this->gerente->fresh()->hasRole(PerfilAcesso::ADMIN));
        $this->assertTrue($this->gerente->fresh()->hasRole('Gerente'));
    }

    public function test_nao_admin_nao_promove_outro_usuario_a_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->put(route('usuarios.update', $this->recepcionista), $this->dadosDe($this->recepcionista, ['papel' => PerfilAcesso::ADMIN]))
            ->assertForbidden();

        $this->assertFalse($this->recepcionista->fresh()->hasRole(PerfilAcesso::ADMIN));
    }

    public function test_nao_admin_nao_altera_o_perfil_de_um_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->put(route('usuarios.update', $this->admin()), $this->dadosDe($this->admin(), ['papel' => 'Recepcao']))
            ->assertForbidden();

        $this->assertTrue($this->admin()->fresh()->hasRole(PerfilAcesso::ADMIN));
    }

    public function test_nao_admin_nao_altera_o_email_de_um_admin(): void
    {
        $this->logarComo($this->gerente);
        $emailOriginal = $this->admin()->email;

        $this->put(route('usuarios.update', $this->admin()), $this->dadosDe($this->admin(), ['email' => 'trocado@teste.com']))
            ->assertForbidden();

        $this->assertSame($emailOriginal, $this->admin()->fresh()->email);
    }

    public function test_nao_admin_nao_altera_a_senha_de_um_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->put(route('usuarios.update', $this->admin()), $this->dadosDe($this->admin(), ['password' => 'outra-senha-123']))
            ->assertForbidden();

        $this->assertTrue(Hash::check('password', $this->admin()->fresh()->password));
    }

    public function test_nao_admin_nao_abre_a_edicao_de_um_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->get(route('usuarios.edit', $this->admin()))->assertForbidden();
    }

    public function test_nao_admin_nao_exclui_um_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->delete(route('usuarios.destroy', $this->admin()))->assertForbidden();

        $this->assertNotSoftDeleted('usuarios', ['id' => $this->admin()->id]);
    }

    public function test_policy_trata_qualquer_grafia_de_admin_como_o_perfil_admin(): void
    {
        foreach (['admin', 'ADMIN', 'Ádmin', "Ad\u{200B}min"] as $grafia) {
            $this->assertFalse($this->gerente->can('create', [Usuario::class, $grafia]), $grafia);
            $this->assertFalse($this->gerente->can('alterarPapel', [$this->recepcionista, $grafia]), $grafia);
            $this->assertTrue($this->admin()->can('create', [Usuario::class, $grafia]), $grafia);
        }

        $this->assertTrue($this->gerente->can('create', [Usuario::class, 'Recepcao']));
    }

    public function test_formulario_de_nao_admin_nao_oferece_o_perfil_admin(): void
    {
        $this->logarComo($this->gerente);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertSee('value="Recepcao"', false)
            ->assertDontSee('value="Admin"', false);

        $this->get(route('usuarios.edit', $this->recepcionista))
            ->assertOk()
            ->assertDontSee('value="Admin"', false);
    }

    // ── Alcada na exclusao (mesma regra da edicao) ─────────────────────────

    public function test_nao_admin_nao_exclui_usuario_de_outra_unidade(): void
    {
        $outraUnidade = $this->criarEmpresaExtra($this->ctx['rede']->id, 'Outra Unidade');
        $deOutraUnidade = $this->criarUsuarioComum($this->ctx['rede'], $outraUnidade, 'Recepcao');
        $this->logarComo($this->gerente);

        $this->delete(route('usuarios.destroy', $deOutraUnidade))->assertForbidden();

        $this->assertNotSoftDeleted('usuarios', ['id' => $deOutraUnidade->id]);
    }

    public function test_nao_admin_continua_editando_e_excluindo_colega_da_unidade(): void
    {
        $this->logarComo($this->gerente);

        $this->put(route('usuarios.update', $this->recepcionista), $this->dadosDe($this->recepcionista, ['nome' => 'Nome Novo', 'papel' => 'Recepcao']))
            ->assertRedirect(route('usuarios.index'));
        $this->assertSame('Nome Novo', $this->recepcionista->fresh()->nome);

        $this->delete(route('usuarios.destroy', $this->recepcionista))->assertRedirect(route('usuarios.index'));
        $this->assertSoftDeleted('usuarios', ['id' => $this->recepcionista->id]);
    }

    // ── Controle positivo: o Admin faz tudo isso ───────────────────────────

    public function test_admin_cria_usuario_admin(): void
    {
        $this->logarComo($this->admin());
        $dados = $this->novoUsuario(PerfilAcesso::ADMIN);

        $this->post(route('usuarios.store'), $dados)->assertRedirect(route('usuarios.index'));

        $this->assertTrue(Usuario::where('email', $dados['email'])->firstOrFail()->hasRole(PerfilAcesso::ADMIN));
    }

    public function test_admin_promove_usuario_a_admin(): void
    {
        $this->logarComo($this->admin());

        $this->put(route('usuarios.update', $this->recepcionista), $this->dadosDe($this->recepcionista, ['papel' => PerfilAcesso::ADMIN]))
            ->assertRedirect(route('usuarios.index'));

        $this->assertTrue($this->recepcionista->fresh()->hasRole(PerfilAcesso::ADMIN));
    }

    public function test_admin_edita_email_e_senha_de_outro_admin(): void
    {
        $outroAdmin = $this->outroAdmin();
        $this->logarComo($this->admin());

        $this->put(route('usuarios.update', $outroAdmin), $this->dadosDe($outroAdmin, [
            'email' => 'admin.novo@teste.com',
            'password' => 'outra-senha-123',
            'papel' => PerfilAcesso::ADMIN,
        ]))->assertRedirect(route('usuarios.index'));

        $atualizado = $outroAdmin->fresh();
        $this->assertSame('admin.novo@teste.com', $atualizado->email);
        $this->assertTrue(Hash::check('outra-senha-123', $atualizado->password));
    }

    public function test_admin_exclui_outro_admin(): void
    {
        $outroAdmin = $this->outroAdmin();
        $this->logarComo($this->admin());

        $this->delete(route('usuarios.destroy', $outroAdmin))->assertRedirect(route('usuarios.index'));

        $this->assertSoftDeleted('usuarios', ['id' => $outroAdmin->id]);
    }

    public function test_formulario_do_admin_oferece_o_perfil_admin(): void
    {
        $this->logarComo($this->admin());

        $this->get(route('usuarios.create'))->assertOk()->assertSee('value="Admin"', false);
    }
}
