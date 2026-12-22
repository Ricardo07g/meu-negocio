<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Password};
use Tests\TestCase;

/**
 * Senha forte como regra unica do sistema (minimo 10, letras e numeros) nas quatro
 * entradas — e sem repetir a atual na redefinicao e no Meu Perfil.
 */
class SenhaForteTest extends TestCase
{
    use RefreshDatabase;

    private const FORTE = 'senhaForte2026';

    private function dadosDeRegistro(string $senha): array
    {
        return [
            'nome' => 'Maria',
            'email' => 'maria@exemplo.test',
            'password' => $senha,
            'password_confirmation' => $senha,
            'empresa' => 'Estudio Maria',
        ];
    }

    private function dadosDeRedefinicao(Usuario $usuario, string $token, string $senha): array
    {
        return [
            'token' => $token,
            'email' => $usuario->email,
            'password' => $senha,
            'password_confirmation' => $senha,
        ];
    }

    /** @return array<string, array<int, string>> */
    private function errosDaSessao(): array
    {
        $erros = app('session.store')->get('errors');

        return is_array($erros) ? $erros : $erros->getBag('default')->getMessages();
    }

    public function test_registro_recusa_senha_curta(): void
    {
        $this->garantirSeedsBase();

        $this->post(route('registrar'), $this->dadosDeRegistro('abc12345'))
            ->assertSessionHasErrors('password');

        $this->assertNull(Usuario::withoutGlobalScopes()->firstWhere('email', 'maria@exemplo.test'));
    }

    public function test_registro_recusa_senha_sem_numero(): void
    {
        $this->garantirSeedsBase();

        $this->post(route('registrar'), $this->dadosDeRegistro('senhasemnumero'))
            ->assertSessionHasErrors('password');
    }

    public function test_redefinicao_recusa_senha_fraca(): void
    {
        $contexto = $this->criarRede();
        $token = Password::createToken($contexto['usuario']);
        $hash = $contexto['usuario']->password;

        $this->post(route('senha.redefinir'), $this->dadosDeRedefinicao($contexto['usuario'], $token, 'abc12345'))
            ->assertSessionHasErrors('password');

        $this->assertSame($hash, $contexto['usuario']->refresh()->password);
    }

    public function test_admin_nao_cria_usuario_com_senha_fraca(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->garantirRole('Recepcao', $contexto['rede']);

        $this->post(route('usuarios.store'), [
            'nome' => 'Atendente',
            'email' => 'atendente@exemplo.test',
            'password' => 'senhasemnumero',
            'papel' => 'Recepcao',
            'empresas' => [$contexto['empresa']->id],
        ])->assertSessionHasErrors('password');
    }

    public function test_perfil_recusa_senha_fraca(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'abc12345',
            'password_confirmation' => 'abc12345',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $contexto['usuario']->refresh()->password));
    }

    public function test_meu_perfil_nao_guarda_a_senha_atual_na_sessao_quando_a_nova_e_recusada(): void
    {
        $this->criarRedeAutenticada();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'abc12345',
            'password_confirmation' => 'abc12345',
        ])->assertSessionHasErrors('password');

        $this->assertNull(session()->getOldInput('senha_atual'));
    }

    public function test_redefinicao_recusa_repetir_a_senha_atual(): void
    {
        $contexto = $this->criarRede();
        $usuario = $contexto['usuario'];
        $usuario->forceFill(['password' => Hash::make(self::FORTE)])->save();
        $hash = $usuario->refresh()->password;
        $token = Password::createToken($usuario);

        $this->post(route('senha.redefinir'), $this->dadosDeRedefinicao($usuario, $token, self::FORTE))
            ->assertSessionHasErrors(['password' => 'A nova senha precisa ser diferente da atual.']);

        $this->assertSame($hash, $usuario->refresh()->password);
    }

    public function test_redefinicao_sem_token_valido_nao_revela_a_senha_atual(): void
    {
        $contexto = $this->criarRede();
        $usuario = $contexto['usuario'];
        $usuario->forceFill(['password' => Hash::make(self::FORTE)])->save();

        $comSenhaAtual = $this->post(route('senha.redefinir'), $this->dadosDeRedefinicao($usuario, 'token-invalido', self::FORTE));
        $erros1 = $this->errosDaSessao();

        $comOutraSenha = $this->post(route('senha.redefinir'), $this->dadosDeRedefinicao($usuario, 'token-invalido', 'outraSenha2026'));
        $erros2 = $this->errosDaSessao();

        $comSenhaAtual->assertSessionHasErrors();
        $comOutraSenha->assertSessionHasErrors();
        $this->assertSame($erros1, $erros2);
        $this->assertStringNotContainsString('diferente da atual', json_encode($erros1, JSON_UNESCAPED_UNICODE));
    }

    public function test_perfil_recusa_repetir_a_senha_atual(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $contexto['usuario']->forceFill(['password' => Hash::make(self::FORTE)])->save();

        $this->post(route('perfil.senha'), [
            'senha_atual' => self::FORTE,
            'password' => self::FORTE,
            'password_confirmation' => self::FORTE,
        ])->assertSessionHasErrors(['password' => 'A nova senha precisa ser diferente da atual.']);
    }

    public function test_admin_editando_com_a_senha_atual_do_funcionario_nao_recebe_aviso_de_repeticao(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $funcionario->forceFill(['password' => Hash::make(self::FORTE)])->save();

        $this->put(route('usuarios.update', $funcionario), [
            'nome' => $funcionario->nome,
            'email' => $funcionario->email,
            'password' => self::FORTE,
            'papel' => 'Recepcao',
            'empresas' => [$contexto['empresa']->id],
        ])->assertSessionHasNoErrors();
    }

    public function test_senha_forte_passa_nas_quatro_entradas(): void
    {
        // Registro
        $this->garantirSeedsBase();
        $this->post(route('registrar'), $this->dadosDeRegistro(self::FORTE))->assertSessionHasNoErrors();
        auth()->logout();

        // Redefinicao
        $contexto = $this->criarRede();
        $token = Password::createToken($contexto['usuario']);
        $this->post(route('senha.redefinir'), $this->dadosDeRedefinicao($contexto['usuario'], $token, self::FORTE))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        // Admin cria usuario e Meu Perfil
        $admin = $this->criarRedeAutenticada();
        $this->garantirRole('Recepcao', $admin['rede']);
        $this->post(route('usuarios.store'), [
            'nome' => 'Atendente',
            'email' => 'atendente@exemplo.test',
            'password' => self::FORTE,
            'papel' => 'Recepcao',
            'empresas' => [$admin['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => self::FORTE,
            'password_confirmation' => self::FORTE,
        ])->assertSessionHasNoErrors();
    }

    public function test_telas_de_senha_mostram_a_regra_de_10_caracteres(): void
    {
        $this->garantirSeedsBase();
        $this->get(route('registrar'))
            ->assertOk()
            ->assertSee('minlength="10"', false)
            ->assertSee('mín. 10 caracteres', false);

        $contexto = $this->criarRedeAutenticada();
        $this->get(route('perfil.index'))
            ->assertOk()
            ->assertSee('minlength="10"', false)
            ->assertSee('Mínimo 10 caracteres, com letras e números', false)
            ->assertDontSee('minlength="8"', false);

        $this->get(route('usuarios.create'))
            ->assertOk()
            ->assertSee('minlength="10"', false)
            ->assertSee('Mínimo 10 caracteres, com letras e números', false);

        auth()->logout();
        $this->get(route('senha.redefinir.form', ['token' => 'abc']))
            ->assertOk()
            ->assertSee('minlength="10"', false)
            ->assertDontSee('8 caracteres', false);
    }
}
