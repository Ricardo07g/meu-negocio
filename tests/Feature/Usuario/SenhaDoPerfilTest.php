<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, ParteDaConfirmacao};
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfirmacaoDeIdentidade};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, RateLimiter};
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\LigaConfirmacao;
use Tests\TestCase;

/**
 * Trocar a propria senha no Meu Perfil (ADR-0038): so a senha atual, nada de "Confirme que e voce".
 * O erro da senha atual conta no bloqueio de 5 (como na troca obrigatoria) — sem isso, o formulario
 * seria um oraculo para adivinhar a senha de uma sessao esquecida aberta.
 */
class SenhaDoPerfilTest extends TestCase
{
    use LigaConfirmacao, RefreshDatabase;

    private Usuario $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $contexto = $this->criarRedeAutenticada();
        $this->usuario = $contexto['usuario'];
        // Mesmo com a rede pedindo confirmacao em tudo, trocar a propria senha nao passa por ela.
        $this->ligarConfirmacao($contexto['rede'], ParteDaConfirmacao::cases());
    }

    /** @param array<string, string> $campos */
    private function trocar(array $campos = []): TestResponse
    {
        return $this->from(route('perfil.index'))->post(route('perfil.senha'), $campos + [
            'senha_atual' => 'password',
            'password' => 'NovaSenha123',
            'password_confirmation' => 'NovaSenha123',
        ]);
    }

    public function test_trocar_senha_pede_so_a_senha_atual(): void
    {
        $this->trocar()->assertRedirect(route('perfil.index'))->assertSessionHas('sucesso');

        $this->assertTrue(Hash::check('NovaSenha123', $this->usuario->refresh()->password));
    }

    public function test_senha_atual_errada_conta_no_bloqueio(): void
    {
        $hash = $this->usuario->password;

        $this->trocar(['senha_atual' => 'errada12345'])
            ->assertRedirect(route('perfil.index'))
            ->assertSessionHasErrors(['senha_atual' => 'A senha atual informada está incorreta.']);

        $this->assertSame($hash, $this->usuario->refresh()->password);
        $this->assertSame(4, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($this->usuario));
    }

    public function test_acertar_a_senha_atual_zera_o_contador(): void
    {
        RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($this->usuario), 600);

        $this->trocar()->assertSessionHas('sucesso');

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($this->usuario));
    }

    public function test_quinta_senha_errada_bloqueia(): void
    {
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($this->usuario), 600);
        }

        $this->trocar(['senha_atual' => 'errada12345'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', app(BloqueioDeConta::class)->mensagem($this->usuario->refresh(), OrigemDoBloqueio::TrocaDeSenha));

        $this->assertGuest();
        $this->assertTrue($this->usuario->refresh()->estaBloqueado());
        $linha = Activity::query()->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)->sole();
        $this->assertSame(OrigemDoBloqueio::TrocaDeSenha->value, $linha->properties['origem']);
    }

    public function test_senha_atual_nao_e_aparada(): void
    {
        $this->usuario->forceFill(['password' => Hash::make('senhaForte2026 ')])->save();
        $this->actingAs($this->usuario->fresh());

        // A senha vale como foi digitada, igual ao login: o espaco do fim faz parte dela.
        $this->trocar(['senha_atual' => 'senhaForte2026 '])->assertSessionHasNoErrors()->assertSessionHas('sucesso');

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($this->usuario));
    }

    public function test_tem_limite_proprio_por_minuto(): void
    {
        // Acao que confere a senha: sem limite, pedidos simultaneos chegam todos ao Hash::check
        // antes do 5o erro ser gravado. A nova senha fraca recusa sem contar no bloqueio.
        for ($i = 0; $i < 5; $i++) {
            $this->trocar(['password' => 'curta', 'password_confirmation' => 'curta'])->assertSessionHasErrors('password');
        }

        $this->trocar(['password' => 'curta', 'password_confirmation' => 'curta'])->assertStatus(429);
    }

    public function test_nova_senha_fraca_nao_conta_no_bloqueio(): void
    {
        $this->trocar(['password' => 'curta', 'password_confirmation' => 'curta'])
            ->assertSessionHasErrors('password');

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($this->usuario));
    }
}
