<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * A alcada de quem edita usuarios sem ser Admin (ADR-0040): a senha e o e-mail de quem da ou aprova
 * desconto sao do Admin e da propria pessoa, e so se da ou tira acesso as unidades que se acessa.
 */
class AlcadaSobreQuemAprovaDescontoTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $ctx;

    private Empresa $filial;

    private Usuario $supervisor;

    private Usuario $gerente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ctx = $this->criarRede('alcada');
        $this->filial = $this->criarEmpresaExtra($this->ctx['rede']->id, 'Filial Norte');
        $this->garantirRole('Supervisor', $this->ctx['rede'])->syncPermissions(['usuario.ver', 'usuario.criar', 'usuario.editar']);
        $this->garantirRole('Recepcao', $this->ctx['rede'])->syncPermissions(['cliente.ver']);
        $this->garantirRole('Gerente', $this->ctx['rede'])->syncPermissions(['usuario.ver', 'usuario.editar', 'desconto.aprovar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->supervisor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Supervisor');
        $this->gerente = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Gerente');
    }

    private function entrar(Usuario $usuario): void
    {
        $this->actingAs($usuario->fresh());
        session(['empresas_atuais' => [$this->ctx['empresa']->id]]);
    }

    /** @param array<string, mixed> $mudou */
    private function editar(Usuario $alvo, array $mudou = []): TestResponse
    {
        return $this->from(route('usuarios.edit', $alvo))->put(route('usuarios.update', $alvo), $mudou + [
            'nome' => $alvo->nome, 'email' => $alvo->email, 'papel' => $alvo->roles->first()->name,
            'empresas' => [$this->ctx['empresa']->id],
        ]);
    }

    /** @return list<int> */
    private function unidadesDe(Usuario $usuario): array
    {
        return $usuario->empresas()->pluck('empresas.id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    // ── Senha e e-mail de quem da ou aprova desconto ──────────────────────

    public function test_nao_admin_nao_troca_a_senha_de_quem_aprova(): void
    {
        $senha = $this->gerente->password;
        $this->entrar($this->supervisor);

        $this->editar($this->gerente, ['password' => 'outra-senha-123'])->assertForbidden();

        $this->assertSame($senha, $this->gerente->fresh()->password);
    }

    public function test_nao_admin_nao_troca_o_email_de_quem_aprova(): void
    {
        $email = $this->gerente->email;
        $this->entrar($this->supervisor);

        $this->editar($this->gerente, ['email' => 'desvio@teste.com'])->assertForbidden();

        $this->assertSame($email, $this->gerente->fresh()->email);
    }

    public function test_vale_tambem_para_quem_so_da_desconto(): void
    {
        $this->garantirRole('Vendedor', $this->ctx['rede'])->forceFill(['limite_desconto' => 5])->save();
        $vendedor = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Vendedor');
        $this->entrar($this->supervisor);

        $this->editar($vendedor, ['password' => 'outra-senha-123'])->assertForbidden();
    }

    public function test_o_formulario_nao_oferece_o_que_a_rota_recusa(): void
    {
        $this->entrar($this->supervisor);

        $this->get(route('usuarios.edit', $this->gerente))->assertOk()
            ->assertSee('data-acesso-travado', false)
            ->assertDontSee('name="password"', false);
    }

    public function test_admin_troca_senha_e_email_de_quem_aprova(): void
    {
        $this->entrar($this->ctx['usuario']);

        $this->editar($this->gerente, ['password' => 'outra-senha-123', 'email' => 'novo@teste.com'])->assertRedirect(route('usuarios.index'));

        $this->assertTrue(Hash::check('outra-senha-123', $this->gerente->fresh()->password));
        $this->assertSame('novo@teste.com', $this->gerente->fresh()->email);
    }

    public function test_quem_aprova_troca_a_propria_senha(): void
    {
        $this->entrar($this->gerente);

        $this->get(route('usuarios.edit', $this->gerente))->assertOk()->assertDontSee('data-acesso-travado', false);
        $this->editar($this->gerente, ['password' => 'outra-senha-123'])->assertRedirect(route('usuarios.index'));

        $this->assertTrue(Hash::check('outra-senha-123', $this->gerente->fresh()->password));
    }

    /** O resto do cadastro segue na alcada de quem edita: nome, foto, se atende. */
    public function test_nao_admin_ainda_edita_o_nome_de_quem_aprova(): void
    {
        $this->entrar($this->supervisor);

        $this->editar($this->gerente, ['nome' => 'Nome Novo', 'password' => ''])->assertRedirect(route('usuarios.index'));

        $this->assertSame('Nome Novo', $this->gerente->fresh()->nome);
    }

    public function test_nao_admin_troca_a_senha_de_colega_sem_poder_de_desconto(): void
    {
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $this->entrar($this->supervisor);

        $this->editar($colega, ['password' => 'outra-senha-123'])->assertRedirect(route('usuarios.index'));

        $this->assertTrue(Hash::check('outra-senha-123', $colega->fresh()->password));
    }

    // ── Unidades ──────────────────────────────────────────────────────────

    public function test_nao_admin_nao_da_a_si_mesmo_outra_unidade(): void
    {
        $this->entrar($this->gerente);

        $this->editar($this->gerente, ['empresas' => [$this->ctx['empresa']->id, $this->filial->id]])->assertSessionHasErrors('empresas.1');

        $this->assertSame([$this->ctx['empresa']->id], $this->unidadesDe($this->gerente));
    }

    public function test_nao_admin_nao_cria_usuario_em_unidade_que_nao_acessa(): void
    {
        $this->entrar($this->supervisor);

        $this->post(route('usuarios.store'), [
            'nome' => 'Nova Pessoa', 'email' => 'nova@teste.com', 'password' => 'senha-forte-123', 'papel' => 'Recepcao',
            'empresas' => [$this->filial->id],
        ])->assertSessionHasErrors('empresas.0');

        $this->assertNull(Usuario::withoutGlobalScopes()->where('email', 'nova@teste.com')->first());
    }

    public function test_nao_admin_nao_define_unidade_padrao_que_nao_acessa(): void
    {
        $this->entrar($this->gerente);

        $this->editar($this->gerente, ['empresa_id' => $this->filial->id])->assertSessionHasErrors('empresa_id');

        $this->assertSame($this->ctx['empresa']->id, $this->gerente->fresh()->empresa_id);
    }

    /** Editar o nome de quem atende em duas unidades nao tira a que o editor nao ve. */
    public function test_editar_preserva_a_unidade_que_o_editor_nao_acessa(): void
    {
        $colega = $this->criarUsuarioComum($this->ctx['rede'], $this->ctx['empresa'], 'Recepcao');
        $colega->empresas()->attach($this->filial->id, ['rede_id' => $this->ctx['rede']->id]);
        $this->entrar($this->supervisor);

        $this->get(route('usuarios.edit', $colega))->assertOk()
            ->assertDontSee('id="empresa-'.$this->filial->id.'"', false)
            ->assertSee('Também acessa: Filial Norte');
        $this->editar($colega, ['nome' => 'Nome Novo'])->assertRedirect(route('usuarios.index'));

        $this->assertSame('Nome Novo', $colega->fresh()->nome);
        $this->assertSame([$this->ctx['empresa']->id, $this->filial->id], $this->unidadesDe($colega));
    }

    public function test_admin_da_e_tira_qualquer_unidade(): void
    {
        $this->entrar($this->ctx['usuario']);

        $this->editar($this->gerente, ['empresas' => [$this->filial->id]])->assertRedirect(route('usuarios.index'));

        $this->assertSame([$this->filial->id], $this->unidadesDe($this->gerente));
    }
}
