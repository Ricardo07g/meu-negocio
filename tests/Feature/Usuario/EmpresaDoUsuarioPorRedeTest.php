<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * As empresas informadas no cadastro de usuario (a default `empresa_id` e as de acesso
 * `empresas[]`) sao sempre da rede de quem esta logado.
 */
class EmpresaDoUsuarioPorRedeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $a;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->criarRede('a');
        $this->b = $this->criarRede('b');
        $this->garantirRole('Recepcao', $this->a['rede']);

        $this->actingAs($this->a['usuario']);
        session(['empresas_atuais' => [$this->a['empresa']->id]]);
    }

    /** @return array<string, mixed> */
    private function payload(array $extra = []): array
    {
        return $extra + [
            'nome' => 'Funcionario Novo',
            'email' => 'novo'.random_int(1, 999_999).'@teste.com',
            'password' => 'senha-forte-123',
            'papel' => 'Recepcao',
            'empresas' => [$this->a['empresa']->id],
        ];
    }

    private function funcionario(): Usuario
    {
        return $this->criarUsuarioComum($this->a['rede'], $this->a['empresa'], 'Recepcao');
    }

    public function test_criar_usuario_com_empresa_default_de_outra_rede_e_422(): void
    {
        $dados = $this->payload(['empresa_id' => $this->b['empresa']->id]);

        $this->from(route('usuarios.create'))
            ->post(route('usuarios.store'), $dados)
            ->assertSessionHasErrors('empresa_id');

        $this->assertNull(Usuario::withoutGlobalScopes()->where('email', $dados['email'])->first());
    }

    public function test_editar_usuario_para_empresa_default_de_outra_rede_e_422(): void
    {
        $funcionario = $this->funcionario();

        $this->from(route('usuarios.edit', $funcionario))
            ->put(route('usuarios.update', $funcionario), $this->payload([
                'email' => $funcionario->email,
                'empresa_id' => $this->b['empresa']->id,
            ]))
            ->assertSessionHasErrors('empresa_id');

        $this->assertSame($this->a['empresa']->id, $funcionario->fresh()->empresa_id);
    }

    public function test_criar_usuario_com_acesso_a_empresa_de_outra_rede_e_422(): void
    {
        $dados = $this->payload(['empresas' => [$this->b['empresa']->id]]);

        $this->from(route('usuarios.create'))
            ->post(route('usuarios.store'), $dados)
            ->assertSessionHasErrors('empresas.0');

        $this->assertNull(Usuario::withoutGlobalScopes()->where('email', $dados['email'])->first());
    }

    public function test_empresa_default_da_propria_rede_e_aceita(): void
    {
        $extra = $this->criarEmpresaExtra($this->a['rede']->id, 'Unidade Dois');
        $dados = $this->payload(['empresa_id' => $extra->id, 'empresas' => [$this->a['empresa']->id, $extra->id]]);

        $this->post(route('usuarios.store'), $dados)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('usuarios.index'));

        $this->assertSame($extra->id, Usuario::where('email', $dados['email'])->firstOrFail()->empresa_id);
    }
}
