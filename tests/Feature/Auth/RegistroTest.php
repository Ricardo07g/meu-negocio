<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cobre o fluxo completo de auto-registro: criar rede + empresa + admin
 * + login automatico ate o dashboard.
 */
class RegistroTest extends TestCase
{
    use RefreshDatabase;

    public function test_usuario_cria_conta_e_loga(): void
    {
        $this->garantirSeedsBase();

        $response = $this->post('/registrar', [
            'nome' => 'Maria Empreendedora',
            'email' => 'maria@meunegocio.test',
            'password' => 'senha-forte-123',
            'password_confirmation' => 'senha-forte-123',
            'empresa' => 'Estudio Maria',
        ]);

        // Loga, mas para na confirmacao de e-mail ate clicar no link (ADR-0022).
        $response->assertRedirect(route('verificacao.aviso'));

        $this->assertAuthenticated();

        $usuario = Usuario::firstWhere('email', 'maria@meunegocio.test');
        $this->assertNotNull($usuario, 'Usuario deveria ter sido criado.');
        $this->assertTrue($usuario->hasRole('Admin'), 'Auto-registro deve atribuir papel Admin.');

        $rede = Rede::find($usuario->rede_id);
        $this->assertNotNull($rede, 'Rede deveria ter sido criada para o admin.');
        $this->assertSame('Estudio Maria', $rede->nome);

        $empresa = Empresa::where('rede_id', $rede->id)->first();
        $this->assertNotNull($empresa, 'Empresa default deveria ter sido criada para a rede.');
        $this->assertSame($empresa->id, $usuario->empresa_id);
    }

    public function test_cadastro_tem_os_campos_rotulados_na_ordem_da_spec(): void
    {
        $this->get(route('registrar'))->assertOk()
            ->assertSeeInOrder(['Seu nome', 'Nome do seu negócio', 'E-mail', 'Crie uma senha', '10 caracteres ou mais', 'Letras e números', 'Repita a senha', 'Criar minha conta', 'Já tenho conta', 'Voltar ao site'])
            ->assertSee('autocomplete="name"', false)
            ->assertSee('autocomplete="organization"', false)
            ->assertSee('autocomplete="new-password"', false)
            ->assertSee('minlength="10"', false)
            ->assertSee('data-regras-senha="password"', false)
            ->assertSee('aria-describedby="regras-da-senha"', false)
            ->assertSee('Sem cartão de crédito');
    }

    public function test_erro_de_validacao_mostra_mensagem_e_mantem_os_campos(): void
    {
        $existente = $this->criarRede('ja-cadastrado')['usuario'];

        $this->followingRedirects()->from(route('registrar'))->post(route('registrar'), [
            'nome' => 'Maria Empreendedora',
            'empresa' => 'Estudio Maria',
            'email' => $existente->email,
            'password' => 'senha-forte-123',
            'password_confirmation' => 'outra-senha-456',
        ])->assertOk()
            ->assertSee('id="email-erro"', false)
            ->assertSee('id="password-erro"', false)
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('value="Maria Empreendedora"', false)
            ->assertSee('value="Estudio Maria"', false)
            ->assertSee('value="'.$existente->email.'"', false)
            ->assertDontSee('senha-forte-123');

        $this->assertGuest();
    }
}
