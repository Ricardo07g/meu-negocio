<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Auth\Mail\RecuperacaoSenhaMailable;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash, Mail, Password};
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Recuperação de senha, ponta a ponta.
 *
 * O fluxo não tinha teste nenhum — e o defeito que isso escondeu foi silencioso
 * do pior jeito: `RedefinirSenhaController::reset` termina com
 * `redirect()->route('login')->with('sucesso', ...)`, mas o login não renderizava
 * flash. A senha era trocada de verdade e o usuário caía numa tela muda, sem
 * distinguir "deu certo" de "não aconteceu nada".
 */
class RecuperacaoSenhaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private function usuario(string $senha = 'senha-antiga-123'): Usuario
    {
        $contexto = $this->criarRede();

        return Usuario::create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'nome' => 'Quem Esqueceu',
            'email' => 'esqueci@teste.com',
            'password' => $senha,
            'ativo' => true,
            'atende' => false,
        ]);
    }

    public function test_tela_de_recuperacao_responde(): void
    {
        $this->get(route('senha.solicitar'))
            ->assertOk()
            ->assertSee('Esqueci minha senha');
    }

    public function test_pedido_envia_o_email_e_cria_o_token(): void
    {
        Mail::fake();
        $usuario = $this->usuario();

        $this->post(route('senha.solicitar.enviar'), ['email' => $usuario->email])
            ->assertRedirect()
            ->assertSessionHas('link_enviado', true)
            ->assertSessionHas('esqueci_senha.email', $usuario->email);

        Mail::assertSent(RecuperacaoSenhaMailable::class, fn ($mail) => $mail->hasTo($usuario->email));

        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $usuario->email)->count());
    }

    /** Segurança: a resposta não pode revelar se o email existe. */
    public function test_email_inexistente_recebe_a_mesma_mensagem(): void
    {
        Mail::fake();
        $this->usuario();

        $resp = $this->post(route('senha.solicitar.enviar'), ['email' => 'ninguem@teste.com']);

        $resp->assertRedirect()
            ->assertSessionHas('link_enviado', true)
            ->assertSessionHas('esqueci_senha.email', 'ninguem@teste.com');
        $resp->assertSessionMissing('erro');
        Mail::assertNothingSent();
    }

    /**
     * Segurança: falhar o envio também não pode revelar que o email existe.
     *
     * Com `MAIL_MAILER=log` nada falhava, então a assimetria dormia. Com transporte
     * real (Resend — ADR-0020) a falha só acontece para quem ESTÁ cadastrado: para
     * um endereço desconhecido o broker devolve INVALID_USER antes de tentar enviar.
     * Sem o catch no controller, "provedor fora do ar" vira um oráculo de cadastro.
     */
    public function test_falha_no_envio_nao_revela_que_o_email_existe(): void
    {
        $usuario = $this->usuario();

        // Referência: endereço desconhecido, ninguém chega a tentar enviar.
        Mail::fake();
        $referencia = $this->post(route('senha.solicitar.enviar'), ['email' => 'ninguem@teste.com']);

        // Agora o transporte cai no meio do envio para um endereço que existe.
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('conexão descartada'));

        $resp = $this->post(route('senha.solicitar.enviar'), ['email' => $usuario->email]);

        $resp->assertRedirect($referencia->headers->get('Location'))
            ->assertSessionMissing('erro')
            ->assertSessionHas('link_enviado', true)
            ->assertSessionHas('esqueci_senha.email', $usuario->email);
    }

    public function test_email_carrega_o_link_com_token_e_destinatario(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $html = (new RecuperacaoSenhaMailable($token, $usuario->email))->render();

        $this->assertStringContainsString(
            route('senha.redefinir.form', ['token' => $token, 'email' => $usuario->email]),
            html_entity_decode($html),
            'Sem o link certo o email não serve para nada.'
        );
    }

    public function test_formulario_de_redefinicao_vem_com_o_email_do_link(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $this->get(route('senha.redefinir.form', ['token' => $token, 'email' => $usuario->email]))
            ->assertOk()
            ->assertSee($usuario->email, false)
            ->assertSee($token, false);
    }

    /**
     * O caso que estava quebrado: a senha trocava, mas a tela não dizia nada.
     */
    public function test_redefinir_troca_a_senha_e_confirma_na_tela_de_login(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $this->followingRedirects()
            ->post(route('senha.redefinir'), [
                'token' => $token,
                'email' => $usuario->email,
                'password' => 'senha-nova-98765',
                'password_confirmation' => 'senha-nova-98765',
            ])
            ->assertOk()
            ->assertSee('Senha redefinida com sucesso');

        $this->assertTrue(
            Hash::check('senha-nova-98765', $usuario->fresh()->password),
            'A senha precisa ter sido trocada de fato.'
        );
    }

    public function test_login_funciona_com_a_senha_nova(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ])->assertRedirect(route('login'));

        $this->post(route('login'), [
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($usuario);
    }

    public function test_token_invalido_e_recusado(): void
    {
        $usuario = $this->usuario();
        Password::broker()->createToken($usuario);

        $this->post(route('senha.redefinir'), [
            'token' => 'token-inventado',
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(
            Hash::check('senha-antiga-123', $usuario->fresh()->password),
            'Token invalido nao pode trocar senha nenhuma.'
        );
    }

    public function test_token_nao_serve_duas_vezes(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $dados = [
            'token' => $token,
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ];

        $this->post(route('senha.redefinir'), $dados)->assertRedirect(route('login'));

        $this->post(route('senha.redefinir'), array_merge($dados, [
            'password' => 'terceira-senha-321',
            'password_confirmation' => 'terceira-senha-321',
        ]))->assertSessionHasErrors('email');

        $this->assertTrue(
            Hash::check('senha-nova-98765', $usuario->fresh()->password),
            'A segunda tentativa com o mesmo token nao pode valer.'
        );
    }

    public function test_confirmacao_divergente_e_senha_curta_sao_recusadas(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'outra-coisa-123',
        ])->assertSessionHasErrors('password');

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $usuario->email,
            'password' => 'curta',
            'password_confirmation' => 'curta',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('senha-antiga-123', $usuario->fresh()->password));
    }

    /**
     * A tela "Confira seu e-mail" e a mesma exista ou nao a conta, e tambem quando o envio falha
     * (ADR-0020): o estado vem do envio do formulario, nunca do resultado do Password::sendResetLink.
     */
    public function test_confirmacao_e_igual_com_e_sem_conta_e_com_falha_no_envio(): void
    {
        $usuario = $this->usuario();
        $paginas = [];

        Mail::fake();
        $paginas['com conta'] = $this->confirmacaoDoPedido($usuario->email);
        Mail::assertSent(RecuperacaoSenhaMailable::class, fn ($mail) => $mail->hasTo($usuario->email));
        $paginas['sem conta'] = $this->confirmacaoDoPedido('ninguem@teste.com');

        // O broker aceita um pedido por minuto por conta: sem esperar, este nem tentaria enviar.
        $this->travel(2)->minutes();
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('conexão descartada'));
        $paginas['falha no envio'] = $this->confirmacaoDoPedido($usuario->email);

        $this->assertSame($paginas['sem conta'], $paginas['com conta']);
        $this->assertSame($paginas['sem conta'], $paginas['falha no envio']);
    }

    public function test_enviar_de_novo_volta_ao_formulario_com_o_email_preenchido(): void
    {
        Mail::fake();
        $this->followingRedirects()->from(route('senha.solicitar'))
            ->post(route('senha.solicitar.enviar'), ['email' => 'quem@teste.com'])
            ->assertSee('Confira seu e-mail')
            ->assertSee('href="'.route('senha.solicitar').'"', false);

        $this->get(route('senha.solicitar'))->assertOk()
            ->assertSee('Enviar o link')
            ->assertSee('value="quem@teste.com"', false)
            ->assertDontSee('Confira seu e-mail');
    }

    public function test_email_digitado_nao_vai_para_a_url(): void
    {
        Mail::fake();
        $local = (string) $this->from(route('senha.solicitar'))
            ->post(route('senha.solicitar.enviar'), ['email' => 'quem+teste@teste.com'])
            ->headers->get('Location');

        $this->assertStringNotContainsString('quem', $local);
        $this->assertStringNotContainsString('teste.com', urldecode($local));
    }

    public function test_redefinicao_mostra_a_conta_como_texto_e_as_regras(): void
    {
        $usuario = $this->usuario();
        $token = Password::broker()->createToken($usuario);

        $this->get(route('senha.redefinir.form', ['token' => $token, 'email' => $usuario->email]))
            ->assertOk()
            ->assertSeeInOrder(['Conta:', $usuario->email])
            ->assertSee('type="hidden" name="email" value="'.$usuario->email.'"', false)
            ->assertSee('data-regras-senha="password"', false)
            ->assertSee('autocomplete="new-password"', false)
            ->assertSee('Salvar a senha nova');
    }

    public function test_link_invalido_mostra_o_aviso_na_tela_de_redefinicao(): void
    {
        $usuario = $this->usuario();
        Password::broker()->createToken($usuario);
        $formulario = route('senha.redefinir.form', ['token' => 'token-errado', 'email' => $usuario->email]);

        $this->followingRedirects()->from($formulario)->post(route('senha.redefinir'), [
            'token' => 'token-errado',
            'email' => $usuario->email,
            'password' => 'senha-nova-456',
            'password_confirmation' => 'senha-nova-456',
        ])->assertOk()->assertSeeInOrder(['role="alert"', __('passwords.token')], false);
    }

    /** O cartao da confirmacao, com o e-mail digitado trocado por um marcador. */
    private function confirmacaoDoPedido(string $email): string
    {
        $html = $this->followingRedirects()->from(route('senha.solicitar'))
            ->post(route('senha.solicitar.enviar'), ['email' => $email])
            ->assertOk()
            ->assertSee('Confira seu e-mail')
            ->assertSee('Se existir uma conta com')
            ->assertSee($email)
            ->assertSee('O link vale por 60 minutos')
            ->getContent();

        $cartao = Str::between((string) $html, 'class="mn-entrada-cartao"', '</main>');

        return str_replace(e($email), '{email}', $cartao);
    }

    /** Computador da recepcao: o e-mail de quem pediu o link nao pode aparecer para a proxima pessoa. */
    public function test_email_digitado_nao_fica_para_a_proxima_pessoa(): void
    {
        Mail::fake();
        $this->followingRedirects()->from(route('senha.solicitar'))
            ->post(route('senha.solicitar.enviar'), ['email' => 'quem@teste.com'])
            ->assertSee('Confira seu e-mail');

        // "Enviar o link de novo" (a proxima tela) ainda vem preenchido...
        $this->get(route('senha.solicitar'))->assertSee('value="quem@teste.com"', false);

        // ...depois disso, ninguem mais ve o e-mail.
        $this->get(route('senha.solicitar'))->assertOk()->assertDontSee('quem@teste.com');
        $this->get(route('login'))->assertOk();
        $this->get(route('senha.solicitar'))->assertDontSee('quem@teste.com');
    }
}
