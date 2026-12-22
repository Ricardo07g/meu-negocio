<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Enums\QuandoTrocarSenha;
use App\Modules\Seguranca\Services\TrocaDeSenha;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A faixa no topo do sistema (spec 2026-12-21, 8.2): avisa 7 dias antes de a senha vencer e quando
 * ha uma troca agendada pelo Admin, com o botao "Trocar agora".
 */
class FaixaDeTrocaDeSenhaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    /** @return array{rede: Rede, usuario: Usuario} */
    private function comPeriodicaLigadaHa(int $dias): array
    {
        $contexto = $this->criarRedeAutenticada();
        $contexto['usuario']->forceFill(['senha_alterada_em' => now()->subDays(300)])->save();
        $contexto['rede']->forceFill([
            'troca_senha_periodica' => true,
            'troca_senha_dias' => 45,
            'troca_senha_desde' => now()->subDays($dias),
        ])->save();

        return $contexto;
    }

    public function test_faixa_aparece_a_7_dias(): void
    {
        $this->comPeriodicaLigadaHa(38);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Sua senha vence em 7 dias.')
            ->assertSee('Trocar agora')
            ->assertSee('href="'.route('senha.trocar').'"', false);
    }

    public function test_faixa_nao_aparece_a_8_dias(): void
    {
        $this->comPeriodicaLigadaHa(37);

        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('Sua senha vence')
            ->assertDontSee('href="'.route('senha.trocar').'"', false);
    }

    public function test_faixa_aparece_com_pedido_agendado(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->travel(1)->minutes();
        app(TrocaDeSenha::class)->pedir($contexto['rede'], QuandoTrocarSenha::Amanha);
        $this->actingAs($contexto['usuario']->fresh());

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('O administrador pediu que toda a equipe crie uma senha nova. A partir de 22/12');
    }

    public function test_faixa_some_depois_de_trocar(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->travel(1)->minutes();
        app(TrocaDeSenha::class)->pedir($contexto['rede'], QuandoTrocarSenha::Amanha);
        $this->travel(1)->minutes();
        $contexto['usuario']->forceFill(['password' => Hash::make('novaSenha2026')])->save();
        $this->actingAs($contexto['usuario']->fresh());

        $this->get(route('dashboard'))->assertOk()->assertDontSee('O administrador pediu');
    }
}
