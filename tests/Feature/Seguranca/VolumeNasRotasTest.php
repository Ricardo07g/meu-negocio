<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Volume de acesso a clientes, ponta a ponta na rota real (GuardaBot parte 2, fase B):
 * acima do limite suave pede "confirme que e voce"; acima do duro recusa e a politica do
 * app age (usuario comum suspenso, Admin nunca) avisando os Admins da rede.
 *
 * Limite pequeno pelo AMBIENTE, antes de a aplicacao subir: routes/web.php le
 * `seguranca.volume.clientes` ao registrar as rotas (e o `route:cache` congela o valor),
 * entao um config() dentro do teste chegaria tarde. Por isso esta classe fica separada do
 * RotasProtegidasTest, que confere os limites padrao.
 */
class VolumeNasRotasTest extends TestCase
{
    use RefreshDatabase;

    private const VARIAVEL = 'SEGURANCA_VOLUME_CLIENTES';

    /** Suave 2, duro 3, janela de 10 min: a 3a requisicao passa do suave, a 4a do duro. */
    private const LIMITES = '2,3,600';

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        $_SERVER[self::VARIAVEL] = $_ENV[self::VARIAVEL] = self::LIMITES;

        parent::setUp();

        config(['guarda-bot.volume.modo' => 'ativo', 'guarda-bot.area_logada.modo' => 'ativo']);
        Mail::fake();

        // Navegador comum: o `guarda-bot.sessao` da rota nao ve nada; so o volume age.
        $this->withHeaders([
            'User-Agent' => self::CHROME,
            'Accept-Language' => 'pt-BR,pt;q=0.9',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'navigate',
        ]);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIAVEL], $_ENV[self::VARIAVEL]);

        parent::tearDown();
    }

    /** @return Collection<int, AvisoDeSegurancaMailable> */
    private function avisos(TipoAviso $tipo, string $para): Collection
    {
        return Mail::sent(AvisoDeSegurancaMailable::class, fn ($m) => $m->tipo === $tipo && $m->hasTo($para));
    }

    public function test_a_rota_le_o_limite_da_config(): void
    {
        $this->assertSame(self::LIMITES, config('seguranca.volume.clientes'));
    }

    public function test_volume_ativo_avisa_o_admin_no_limite_duro(): void
    {
        $ctx = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $comum->givePermissionTo('cliente.ver');
        $this->actingAs($comum);

        // Ate o suave: navega.
        $this->get(route('clientes.index'))->assertOk();
        $this->get(route('clientes.index'))->assertOk();

        // Passou do suave: confirme que e voce. Ninguem suspenso, ninguem avisado.
        $this->get(route('clientes.index'))->assertRedirect(route('identidade.confirmar'));
        $this->assertFalse($comum->refresh()->estaSuspenso());
        Mail::assertNothingSent();

        // Passou do duro: recusa, suspende e avisa os Admins da rede (nunca o proprio). A
        // propria requisicao que suspendeu ja encerra a sessao, com a mensagem generica.
        $this->get(route('clientes.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.']);
        $this->assertGuest();

        $comum->refresh();
        $this->assertTrue($comum->estaSuspenso());
        foreach ([$ctx['usuario'], $outroAdmin] as $admin) {
            $aviso = $this->avisos(TipoAviso::UsuarioSuspenso, $admin->email)->sole();
            $this->assertSame($comum->nome, $aviso->detalhes['usuario']);
        }
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($comum->email));
    }

    public function test_volume_ativo_no_admin_nao_suspende_e_exige_a_confirmacao(): void
    {
        $ctx = $this->criarRedeAutenticada();
        $admin = $ctx['usuario'];
        $outroAdmin = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');

        $this->get(route('clientes.index'))->assertOk();
        $this->get(route('clientes.index'))->assertOk();
        $this->get(route('clientes.index'))->assertRedirect(route('identidade.confirmar'));
        $this->get(route('clientes.index'))->assertStatus(429);

        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertTrue((bool) session(ConfirmacaoDeIdentidade::CHAVE_EXIGIDA));
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $outroAdmin->email));

        // A sessao continua, mas toda a area logada pede a confirmacao (tela e JSON).
        $this->get(route('dashboard'))->assertRedirect(route('identidade.confirmar'));
        $this->getJson(route('clientes.buscar', ['q' => 'cl']))
            ->assertStatus(423)
            ->assertJson(['confirmar_url' => route('identidade.confirmar')]);
        $this->assertAuthenticatedAs($admin);
    }
}
