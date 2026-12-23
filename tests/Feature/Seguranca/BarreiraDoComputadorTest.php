<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Enums\QuandoTrocarSenha;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\{ComputadorAutorizado, ConfirmacaoDeIdentidade, TrocaDeSenha};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cookie, Log};
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A barreira `exigir.computador.autorizado` (spec 2026-12-22, 8.4): com o item ligado, quem nao
 * tem autorizacao valida neste navegador so alcanca a tela de pedido (e sair).
 */
class BarreiraDoComputadorTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->token = Str::random(40);
    }

    /** @return array{rede: Rede, empresa: Empresa, admin: Usuario, comum: Usuario} item ligado, logado como o funcionario */
    private function redeComItem(): array
    {
        $contexto = $this->criarRede('a');
        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $this->actingAs($comum);

        return ['rede' => $contexto['rede'], 'empresa' => $contexto['empresa'], 'admin' => $contexto['usuario'], 'comum' => $comum];
    }

    private function autorizar(Usuario $usuario, array $atributos = []): AutorizacaoDeComputador
    {
        return AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->token)->create(['usuario_id' => $usuario->id, ...$atributos]);
    }

    private function comCracha(): static
    {
        return $this->withCookie(ComputadorAutorizado::COOKIE, $this->token);
    }

    public function test_item_desligado_passa(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_sem_cracha_vai_para_a_tela_de_pedido_e_guarda_o_destino(): void
    {
        $this->redeComItem();

        $this->get(route('clientes.index'))->assertRedirect(route('computador.autorizacao'));
        $this->assertSame(route('clientes.index'), session('url.intended'));
    }

    public function test_cracha_sem_autorizacao_vai_para_a_tela_de_pedido(): void
    {
        $this->redeComItem();

        $this->comCracha()->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));
    }

    public function test_autorizacao_valida_passa(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $this->autorizar($comum);

        $this->comCracha()->get(route('dashboard'))->assertOk();
    }

    public function test_autorizacao_vencida_volta_para_a_tela_de_pedido(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $autorizacao = $this->autorizar($comum, ['expira_em' => now()->addHour()]);

        $this->comCracha()->get(route('dashboard'))->assertOk();
        $this->travelTo($autorizacao->expira_em);
        $this->comCracha()->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));
    }

    public function test_autorizacao_revogada_volta_para_a_tela_de_pedido(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $autorizacao = $this->autorizar($comum);
        $this->actingAs($admin);
        app(ComputadorAutorizado::class)->revogar($autorizacao, $admin, request());
        $this->actingAs($comum);

        $this->comCracha()->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));
    }

    public function test_cracha_de_outra_pessoa_nao_vale(): void
    {
        ['rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $maria = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $this->autorizar($maria);

        // Ana (logada) no navegador em que a Maria foi aprovada: o cracha e do navegador, a autorizacao e da Maria.
        $this->comCracha()->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));
    }

    public function test_json_recebe_403_com_o_cabecalho_e_o_endereco(): void
    {
        $this->redeComItem();

        $this->getJson(route('dashboard'))
            ->assertForbidden()
            ->assertHeader('X-Computador-Autorizado', '1')
            ->assertJsonPath('computador_autorizado', true)
            ->assertJsonPath('computador_url', route('computador.autorizacao'))
            ->assertJsonPath('message', 'Este computador ainda não foi liberado para você. Peça a autorização para continuar.');
        $this->assertNull(session('url.intended'));
    }

    public function test_admin_tambem_e_barrado(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);

        $this->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));
        $this->get(route('seguranca.configuracoes'))->assertRedirect(route('computador.autorizacao'));
    }

    public function test_tela_de_pedido_abre_sem_laco(): void
    {
        ['rede' => $rede] = $this->redeComItem();
        // Mesmo com a troca de senha pedida e o 2FA exigido, a tela de pedido abre.
        $rede->forceFill(['exigir_2fa' => true])->save();
        app(TrocaDeSenha::class)->pedir($rede, QuandoTrocarSenha::Agora);
        $this->actingAs(auth()->user()->fresh());

        $this->get(route('computador.autorizacao'))->assertOk()->assertSee('Este computador ainda não foi liberado para você');
    }

    public function test_computador_vem_antes_da_troca_de_senha_e_do_2fa(): void
    {
        ['rede' => $rede, 'comum' => $comum] = $this->redeComItem();
        $rede->forceFill(['exigir_2fa' => true])->save();
        $this->travel(1)->minutes();
        app(TrocaDeSenha::class)->pedir($rede, QuandoTrocarSenha::Agora);
        $this->actingAs($comum->fresh());

        $this->get(route('dashboard'))->assertRedirect(route('computador.autorizacao'));

        $this->autorizar($comum);
        $this->comCracha()->get(route('dashboard'))->assertRedirect(route('senha.trocar'));
    }

    public function test_confirmacao_exigida_por_risco_nao_entra_em_laco(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        $this->redeComItem();
        $sessao = [ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true];

        $this->withSession($sessao)->get(route('dashboard'))->assertRedirect(route('identidade.confirmar'));
        $this->withSession($sessao)->get(route('identidade.confirmar'))->assertOk();
    }

    public function test_modo_desligado_no_ambiente_passa_mesmo_com_o_item_ligado(): void
    {
        $this->redeComItem();
        config(['seguranca.computador_autorizado.modo' => 'desligado']);

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_modo_desligado_no_ambiente_deixa_uma_linha_no_log(): void
    {
        ['rede' => $rede, 'comum' => $comum] = $this->redeComItem();
        config(['seguranca.computador_autorizado.modo' => 'desligado']);
        Log::shouldReceive('channel')->with('seguranca')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(fn (string $evento, array $contexto): bool => $evento === 'seguranca.computador_autorizado_desligado_no_ambiente'
            && $contexto === ['usuario_id' => $comum->id, 'rede_id' => $rede->id]);

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_autorizado_renova_o_cracha_uma_vez_por_dia(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $this->autorizar($comum, ['expira_em' => now()->addMonths(3)]);

        // O cookie vale 400 dias a partir de quando sai: renovado no uso, nao vence no meio do expediente.
        $hoje = now((string) config('auditoria.fuso'))->toDateString();
        $ontem = now((string) config('auditoria.fuso'))->subDay()->toDateString();

        $this->comCracha()->get(route('dashboard'))->assertOk()->assertCookie(ComputadorAutorizado::COOKIE, $this->token);
        // O CookieJar e singleton no teste (em producao cada requisicao comeca do zero): esvazia a fila.
        Cookie::flushQueuedCookies();
        $this->comCracha()->withSession([ComputadorAutorizado::CHAVE_CRACHA_RENOVADO => $hoje])
            ->get(route('dashboard'))->assertOk()->assertCookieMissing(ComputadorAutorizado::COOKIE);
        $this->comCracha()->withSession([ComputadorAutorizado::CHAVE_CRACHA_RENOVADO => $ontem])
            ->get(route('dashboard'))->assertOk()->assertCookie(ComputadorAutorizado::COOKIE, $this->token);
    }

    public function test_download_barrado_volta_para_a_pagina_anterior_e_nao_para_o_arquivo(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);

        $this->get(route('auditoria.pdf'), ['Referer' => route('auditoria.index')])->assertRedirect(route('computador.autorizacao'));

        $this->assertSame(route('auditoria.index'), session('url.intended'));
    }

    public function test_logout_continua_livre(): void
    {
        $this->redeComItem();

        $this->post(route('logout'))->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_pedido_mostra_o_passo_atual_no_painel(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->doToken($this->token)->create(['usuario_id' => $comum->id]);

        $this->comCracha()->get(route('computador.autorizacao'))->assertOk()
            ->assertSee('Pedido enviado. Aguardando aprovação')
            ->assertSee('Este computador precisa de liberação')
            ->assertSeeInOrder(['Pedir a autorização', 'aria-current="step"', 'O administrador aprova', 'O sistema abre sozinho'], false);
    }
}
