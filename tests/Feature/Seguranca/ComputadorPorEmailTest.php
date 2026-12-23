<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Mail\ConfirmarComputadorMailable;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Route};
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * O link do e-mail do Admin (spec 2026-12-22, 8.6): publico, assinado, 30 min, uso unico. O GET so
 * mostra a pagina com o botao (antivirus abrem links sozinhos); o POST aprova o computador onde o
 * Admin pediu — que entra sozinho na consulta seguinte.
 */
class ComputadorPorEmailTest extends TestCase
{
    use RefreshDatabase;

    private const MSG_INVALIDO = 'Este link não vale mais. Peça um link novo na tela do computador.';

    private string $tokenDoNavegador;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->tokenDoNavegador = Str::random(40);
    }

    /** @return array{rede: Rede, admin: Usuario, url: string, pedido: AutorizacaoDeComputador} o Admin chegou a tela num navegador novo; o link saiu por e-mail */
    private function linkDoAdmin(string $sufixo = 'a'): array
    {
        $contexto = $this->criarRede($sufixo);
        $contexto['rede']->forceFill(['computador_autorizado' => true, 'computador_autorizado_meses' => 6])->save();
        $this->actingAs($contexto['usuario']);
        $this->withCookie(ComputadorAutorizado::COOKIE, $this->tokenDoNavegador)->get(route('computador.autorizacao'))->assertOk();

        $url = '';
        Mail::assertSent(ConfirmarComputadorMailable::class, function (ConfirmarComputadorMailable $m) use (&$url): bool {
            $url = $m->url;

            return true;
        });

        // O link e aberto em outro aparelho (o celular), sem login e sem o cracha do computador.
        auth()->logout();
        $this->flushSession();
        $this->defaultCookies = [];

        return ['rede' => $contexto['rede'], 'admin' => $contexto['usuario'], 'url' => $url, 'pedido' => AutorizacaoDeComputador::query()->withoutGlobalScopes()->latest('id')->firstOrFail()];
    }

    /** Assina como o app: o caminho com a assinatura, na raiz do `app.url`. */
    private function assinar(int $id, string $token): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('computador.email.mostrar', now()->addMinutes(30), ['autorizacao' => $id, 'token' => $token], absolute: false);
    }

    public function test_link_usa_o_endereco_do_app_e_nao_o_host_da_requisicao(): void
    {
        config(['app.url' => 'https://app.exemplo.test']);
        $contexto = $this->criarRede('a');
        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        $this->actingAs($contexto['usuario']);

        $this->withHeaders(['X-Forwarded-Host' => 'outro-host.test', 'X-Forwarded-Proto' => 'https'])
            ->withCookie(ComputadorAutorizado::COOKIE, $this->tokenDoNavegador)
            ->get(route('computador.autorizacao'))->assertOk();

        $url = '';
        Mail::assertSent(ConfirmarComputadorMailable::class, function (ConfirmarComputadorMailable $m) use (&$url): bool {
            $url = $m->url;

            return true;
        });
        $this->assertStringStartsWith('https://app.exemplo.test/computador/email/', $url);
        $this->assertStringNotContainsString('outro-host.test', $url);

        // A assinatura nao depende do host: o link vale no endereco em que o app responde.
        auth()->logout();
        $caminho = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->post($caminho)->assertOk()->assertSee('Pronto. Pode voltar ao computador');
    }

    public function test_get_mostra_a_pagina_sem_login_e_nao_aprova(): void
    {
        ['url' => $url, 'pedido' => $pedido] = $this->linkDoAdmin();

        $this->get($url)
            ->assertOk()
            ->assertSee('Autorizar este computador?')
            ->assertSee($pedido->navegador)
            ->assertSee('Autorizar este computador');

        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
        $this->assertNotNull($pedido->link_hash);
    }

    public function test_post_aprova_e_o_computador_original_entra(): void
    {
        ['url' => $url, 'pedido' => $pedido, 'admin' => $admin] = $this->linkDoAdmin();

        $this->post($url)->assertOk()->assertSee('Pronto. Pode voltar ao computador: ele entra sozinho.');

        $pedido->refresh();
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $pedido->situacao);
        $this->assertSame(FormaDeAprovacao::Email, $pedido->forma);
        $this->assertNull($pedido->decidida_por_id);
        $this->assertNull($pedido->link_hash);
        $this->assertSame('2027-06-23 03:00:00', $pedido->expira_em?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::AutorizouComputador->value)->where('causer_id', $admin->id)->count());

        $this->actingAs($admin);
        $this->withCookie(ComputadorAutorizado::COOKIE, $this->tokenDoNavegador)->get(route('dashboard'))->assertOk();
    }

    public function test_segundo_post_diz_que_o_link_nao_vale_mais(): void
    {
        ['url' => $url] = $this->linkDoAdmin();
        $this->post($url)->assertOk();

        $this->post($url)->assertStatus(410)->assertSee(self::MSG_INVALIDO);
    }

    public function test_link_vencido_nao_vale(): void
    {
        ['url' => $url, 'pedido' => $pedido] = $this->linkDoAdmin();
        $this->travel(31)->minutes();

        $this->get($url)->assertStatus(410)->assertSee(self::MSG_INVALIDO)->assertDontSee('Autorizar este computador?');
        $this->post($url)->assertStatus(410);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_assinatura_adulterada_nao_vale(): void
    {
        ['url' => $url, 'pedido' => $pedido] = $this->linkDoAdmin();
        $adulterada = preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $url);

        $this->post((string) $adulterada)->assertStatus(410)->assertSee(self::MSG_INVALIDO);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_token_trocado_nao_vale_mesmo_assinado(): void
    {
        ['pedido' => $pedido] = $this->linkDoAdmin();
        $outro = $this->assinar($pedido->id, Str::random(40));

        $this->post($outro)->assertStatus(410);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_link_novo_invalida_o_anterior(): void
    {
        ['url' => $antigo, 'admin' => $admin, 'pedido' => $pedido] = $this->linkDoAdmin();
        app(ComputadorAutorizado::class)->enviarLinkAoAdmin($pedido->refresh());

        $this->post($antigo)->assertStatus(410);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_link_de_pedido_de_funcionario_nao_aprova(): void
    {
        ['rede' => $rede, 'pedido' => $pedidoDoAdmin] = $this->linkDoAdmin();
        $empresa = $rede->empresas()->firstOrFail();
        $comum = $this->criarUsuarioComum($rede, $empresa);
        $token = Str::random(40);
        $pedido = $pedidoDoAdmin->replicate();
        $pedido->forceFill(['usuario_id' => $comum->id, 'link_hash' => hash('sha256', $token), 'link_expira_em' => now()->addMinutes(30)])->save();
        $url = $this->assinar($pedido->id, $token);

        $this->post($url)->assertStatus(410);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_link_de_admin_desativado_ou_suspenso_nao_vale(): void
    {
        foreach (['ativo' => false, 'suspenso_em' => now()] as $coluna => $valor) {
            ['url' => $url, 'admin' => $admin, 'pedido' => $pedido] = $this->linkDoAdmin($coluna === 'ativo' ? 'a' : 'b');
            $admin->forceFill([$coluna => $valor])->saveQuietly();

            $this->get($url)->assertStatus(410);
            $this->post($url)->assertStatus(410);
            $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
        }
    }

    public function test_link_aberto_com_usuario_de_outra_rede_logado_aprova_so_o_pedido_do_link(): void
    {
        ['url' => $url, 'pedido' => $pedido, 'rede' => $redeA] = $this->linkDoAdmin('a');
        $redeB = $this->criarRede('b');
        $this->actingAs($redeB['usuario']);

        $this->post($url)->assertOk();

        $this->assertSame(SituacaoDaAutorizacao::Aprovada, AutorizacaoDeComputador::withoutGlobalScopes()->findOrFail($pedido->id)->situacao);
        $linha = Activity::query()->where('description', DescricaoAtividade::AutorizouComputador->value)->sole();
        $this->assertSame($redeA->id, (int) $linha->getAttribute('rede_id'));
    }

    public function test_post_publico_passa_pelo_guarda_bot(): void
    {
        $rota = Route::getRoutes()->getByName('computador.email.confirmar');

        $this->assertNotNull($rota);
        $this->assertContains('guarda-bot', $rota->gatherMiddleware());
        $this->assertNotContains('auth', $rota->gatherMiddleware());
    }

    public function test_link_do_email_mostra_o_painel_de_aprovacao(): void
    {
        ['url' => $url] = $this->linkDoAdmin();

        $this->get($url)->assertOk()
            ->assertSee('Aprovar um computador novo')
            ->assertSeeInOrder(['Autorizar este computador?', 'Não foi você?'])
            ->assertDontSee('href="'.route('home').'"', false);
    }
}
