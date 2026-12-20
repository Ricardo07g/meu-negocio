<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/** Alerta de recomendacao de 2FA na listagem de usuarios (a configuracao mora em Seguranca > Configuracoes). */
class AlertaDoisFatoresTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    public function test_admin_ve_a_recomendacao_com_a_contagem(): void
    {
        $c = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($c['usuario']);
        $this->criarUsuarioComum($c['rede'], $c['empresa']);
        $this->criarUsuarioComum($c['rede'], $c['empresa'])->forceFill(['ativo' => false])->save();
        $this->criarUsuarioComum($c['rede'], $c['empresa'])->forceFill(['suspenso_em' => now()])->save();

        $this->get(route('usuarios.index'))
            ->assertOk()
            ->assertSee('Recomendação:')
            ->assertSee('1 de 2 ainda não configuraram')
            ->assertSee(route('seguranca.configuracoes'), false)
            ->assertSee('feather-shield', false)
            ->assertSee('Configurar');
    }

    public function test_sem_ninguem_pendente_a_recomendacao_muda_o_texto(): void
    {
        $c = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($c['usuario']);

        $this->get(route('usuarios.index'))
            ->assertOk()
            ->assertSee('Hoje todos já configuraram, e exigir garante o mesmo para quem entrar depois.')
            ->assertDontSee('ainda não configuraram')
            ->assertDontSee('cada pessoa decide se usa');
    }

    public function test_com_exigencia_ligada_mostra_a_linha_de_obrigatoria(): void
    {
        $c = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($c['usuario']);
        $c['rede']->forceFill(['exigir_2fa' => true])->save();

        $this->get(route('usuarios.index'))
            ->assertOk()
            ->assertSee('obrigatória')
            ->assertSee('Quem ainda não configurou é levado a configurar no próximo acesso.')
            ->assertDontSee('Recomendação:')
            ->assertSee(route('seguranca.configuracoes'), false);
    }

    public function test_card_antigo_saiu(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('usuarios.index'))->assertOk()
            ->assertDontSee('Exigir de todos')
            ->assertDontSee('Tornar opcional');
    }

    public function test_nao_admin_nao_ve_a_recomendacao(): void
    {
        $c = $this->criarRede();
        $gerente = $this->criarUsuarioComum($c['rede'], $c['empresa'], 'Gerente');
        $gerente->givePermissionTo(['usuario.ver']);

        $this->actingAs($gerente)->get(route('usuarios.index'))->assertOk()
            ->assertDontSee('Recomendação:')
            ->assertDontSee('obrigatória')
            ->assertDontSee(route('seguranca.configuracoes'), false);
    }

    public function test_rota_antiga_nao_existe(): void
    {
        $this->assertFalse(Route::has('rede.exigir-2fa'));
    }
}
