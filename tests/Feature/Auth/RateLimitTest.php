<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Limites das rotas POST publicas de autenticacao. Login: 5 tentativas por minuto por pessoa
 * (e-mail normalizado + IP) e 20 por IP — pessoas diferentes do mesmo escritorio entram no mesmo
 * minuto, e a varredura de muitos e-mails a partir de um endereco para no teto. Registro: 5 por
 * minuto por IP (`throttle:5,1`). Nao substitui o GuardaBot nem o 2FA; eleva o custo basico de
 * forca bruta (FECH-019).
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_bloqueia_apos_5_tentativas_por_minuto(): void
    {
        $this->criarRede('rate');

        for ($i = 0; $i < 5; $i++) {
            $this->from(route('login'))->post('/login', [
                'email' => 'desconhecido@teste.com',
                'password' => 'senha-errada',
            ])->assertRedirect(route('login'));
        }

        $resposta = $this->from(route('login'))->post('/login', [
            'email' => 'desconhecido@teste.com',
            'password' => 'senha-errada',
        ]);

        $resposta->assertStatus(429);
    }

    public function test_pessoas_diferentes_do_mesmo_escritorio_entram_no_mesmo_minuto(): void
    {
        $contexto = $this->criarRede('escritorio');

        // Oito pessoas atras do mesmo IP (a recepcao da clinica): o limite e por pessoa, nao por
        // rede do escritorio. Antes, a sexta tomava 429 com a senha certa.
        for ($i = 1; $i <= 8; $i++) {
            $pessoa = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);

            $this->post('/login', ['email' => $pessoa->email, 'password' => 'password'])
                ->assertRedirect();
            $this->assertAuthenticatedAs($pessoa);
            auth()->logout();
        }
    }

    public function test_login_tem_teto_por_ip_contra_varredura_de_emails(): void
    {
        $this->criarRede('varredura');

        for ($i = 1; $i <= 20; $i++) {
            $this->from(route('login'))->post('/login', [
                'email' => "varredura{$i}@exemplo.test",
                'password' => 'senha-errada',
            ])->assertRedirect(route('login'));
        }

        $this->from(route('login'))->post('/login', [
            'email' => 'varredura21@exemplo.test',
            'password' => 'senha-errada',
        ])->assertStatus(429);
    }

    public function test_limite_da_pessoa_ignora_maiusculas_e_espacos_no_email(): void
    {
        $this->criarRede('grafia');

        foreach (['Alvo@Exemplo.test', 'alvo@exemplo.test', ' ALVO@exemplo.test', 'alvo@EXEMPLO.test', 'Alvo@exemplo.TEST'] as $grafia) {
            $this->from(route('login'))->post('/login', ['email' => $grafia, 'password' => 'senha-errada'])
                ->assertRedirect(route('login'));
        }

        $this->from(route('login'))->post('/login', ['email' => 'alvo@exemplo.test', 'password' => 'senha-errada'])
            ->assertStatus(429);
    }

    public function test_email_em_lista_nao_derruba_o_login(): void
    {
        // A chave do limite le o e-mail antes da validacao: lista nao pode virar 500.
        $this->from(route('login'))->post('/login', ['email' => ['alguem@exemplo.test'], 'password' => 'x'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    public function test_a_mesma_pessoa_de_outro_ip_ainda_entra(): void
    {
        $contexto = $this->criarRede('outro-ip');
        $pessoa = $contexto['usuario'];

        // Alguem erra 5 vezes a senha desta pessoa a partir de um endereco...
        for ($i = 0; $i < 5; $i++) {
            $this->from(route('login'))->post('/login', ['email' => $pessoa->email, 'password' => 'senha-errada']);
        }
        $this->from(route('login'))->post('/login', ['email' => $pessoa->email, 'password' => 'senha-errada'])
            ->assertStatus(429);

        // ...e a dona da conta, de outro endereco, continua entrando: o limite nao vira trava de conta.
        // 198.51.100.0/24 e faixa reservada para documentacao (RFC 5737), nao um endereco real.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->post('/login', ['email' => $pessoa->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($pessoa);
    }

    public function test_registrar_bloqueia_apos_5_tentativas_por_minuto(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->from(route('registrar'))->post('/registrar', [
                'rede_nome' => '',
            ]);
        }

        $resposta = $this->from(route('registrar'))->post('/registrar', [
            'rede_nome' => '',
        ]);

        $resposta->assertStatus(429);
    }
}
