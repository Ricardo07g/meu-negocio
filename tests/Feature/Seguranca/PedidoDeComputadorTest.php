<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Mail\{ConfirmarComputadorMailable, PedidoDeComputadorMailable};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tela de pedido do computador e os e-mails (spec 2026-12-22, 8.5, 8.6 e 8.9): a pessoa pede, os
 * Admins sao avisados, a tela mostra o estado e consulta a situacao; o Admin recebe o link.
 */
class PedidoDeComputadorTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->token = Str::random(40);
    }

    /** @return array{rede: Rede, empresa: Empresa, admin: Usuario, outroAdmin: Usuario, comum: Usuario} logado como o funcionario */
    private function redeComItem(string $sufixo = 'a'): array
    {
        $contexto = $this->criarRede($sufixo);
        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $comum->forceFill(['nome' => 'Ana Souza'])->saveQuietly();
        $this->actingAs($comum);

        return ['rede' => $contexto['rede'], 'empresa' => $contexto['empresa'], 'admin' => $contexto['usuario'], 'outroAdmin' => $outroAdmin, 'comum' => $comum->fresh()];
    }

    private function comCracha(): static
    {
        return $this->withCookie(ComputadorAutorizado::COOKIE, $this->token);
    }

    /** @return list<string> */
    private function avisadosDoPedido(): array
    {
        return Mail::sent(PedidoDeComputadorMailable::class)->flatMap(fn ($m) => collect($m->to)->pluck('address'))->values()->all();
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_tela_pede_a_autorizacao_com_o_nome_da_pessoa(): void
    {
        $this->redeComItem();

        $this->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('Este computador ainda não foi liberado para você')
            ->assertSee('Ana, a sua empresa só permite usar o sistema em computadores aprovados por um Admin.')
            ->assertSee('Onde fica este computador?')
            ->assertSee('Pedir autorização')
            ->assertSee('Sair');
    }

    public function test_tela_com_autorizacao_valida_volta_ao_destino(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->token)->create(['usuario_id' => $comum->id]);

        $this->comCracha()->withSession(['url.intended' => route('clientes.index')])
            ->get(route('computador.autorizacao'))
            ->assertRedirect(route('clientes.index'));
    }

    public function test_tela_com_o_item_desligado_volta_ao_painel(): void
    {
        ['rede' => $rede] = $this->redeComItem();
        $rede->forceFill(['computador_autorizado' => false])->save();

        $this->get(route('computador.autorizacao'))->assertRedirect(route('dashboard'));
    }

    // ── Pedido ────────────────────────────────────────────────────────────

    public function test_pedir_sem_cracha_cria_o_cracha_e_grava_o_hash_dele(): void
    {
        ['comum' => $comum] = $this->redeComItem();

        $resposta = $this->post(route('computador.autorizacao.pedir'), ['nome' => 'Recepção']);

        $resposta->assertRedirect(route('computador.autorizacao'));
        $token = $resposta->getCookie(ComputadorAutorizado::COOKIE)?->getValue();
        $this->assertIsString($token);
        $pedido = AutorizacaoDeComputador::query()->sole();
        $this->assertSame(hash('sha256', $token), $pedido->computador_hash);
        $this->assertSame($comum->id, $pedido->usuario_id);
        $this->assertSame('Recepção', $pedido->nome);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->situacao);
    }

    public function test_pedir_avisa_os_admins_da_rede_e_so_eles(): void
    {
        // Sem ninguem logado entre as redes: criar perfil de outra rede logado nela e recusado (ADR-0025).
        ['admin' => $adminB] = $this->redeComItem('b');
        auth()->logout();
        ['admin' => $admin, 'outroAdmin' => $outroAdmin, 'rede' => $rede, 'empresa' => $empresa, 'comum' => $ana] = $this->redeComItem('a');
        $suspenso = $this->criarUsuarioComum($rede, $empresa, PerfilAcesso::ADMIN);
        $suspenso->forceFill(['suspenso_em' => now()])->saveQuietly();
        $this->actingAs($ana);

        $this->comCracha()->post(route('computador.autorizacao.pedir'), ['nome' => 'Recepção'])->assertRedirect();

        $avisados = $this->avisadosDoPedido();
        sort($avisados);
        $esperados = [$admin->email, $outroAdmin->email];
        sort($esperados);
        $this->assertSame($esperados, $avisados);
        $this->assertNotContains($adminB->email, $avisados);
        Mail::assertSent(PedidoDeComputadorMailable::class, fn (PedidoDeComputadorMailable $m) => $m->nomeDaPessoa === 'Ana Souza'
            && $m->nomeDoComputador === 'Recepção'
            && $m->link === route('seguranca.computadores'));
    }

    public function test_pedir_de_novo_nao_manda_outro_email(): void
    {
        $this->redeComItem();

        $this->comCracha()->post(route('computador.autorizacao.pedir'))->assertRedirect();
        $this->comCracha()->post(route('computador.autorizacao.pedir'))->assertRedirect();

        $this->assertSame(1, AutorizacaoDeComputador::query()->count());
        $this->assertCount(2, $this->avisadosDoPedido());
    }

    public function test_nome_acima_de_40_caracteres_e_recusado(): void
    {
        $this->redeComItem();

        $this->comCracha()->post(route('computador.autorizacao.pedir'), ['nome' => str_repeat('a', 41)])
            ->assertSessionHasErrors('nome');
        $this->assertSame(0, AutorizacaoDeComputador::query()->count());
    }

    public function test_pedir_tem_limite_por_minuto(): void
    {
        $this->redeComItem();

        foreach (range(1, 5) as $_) {
            $this->comCracha()->post(route('computador.autorizacao.pedir'))->assertRedirect();
        }

        $this->comCracha()->post(route('computador.autorizacao.pedir'))->assertStatus(429);
    }

    public function test_teto_de_emails_da_rede_retem_o_aviso_mas_grava_o_pedido(): void
    {
        config(['seguranca.computador_autorizado.teto_emails_por_hora' => 1]);
        ['rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $this->comCracha()->post(route('computador.autorizacao.pedir'))->assertRedirect();
        $this->actingAs($this->criarUsuarioComum($rede, $empresa, 'Recepcao'));

        $this->withCookie(ComputadorAutorizado::COOKIE, Str::random(40))->post(route('computador.autorizacao.pedir'))->assertRedirect();

        $this->assertSame(2, AutorizacaoDeComputador::query()->count());
        $this->assertCount(2, $this->avisadosDoPedido(), 'So o primeiro pedido (para os dois Admins) sai por e-mail.');
    }

    // ── Estados ───────────────────────────────────────────────────────────

    public function test_esperando_mostra_o_pedido_e_que_entra_sozinho(): void
    {
        $this->redeComItem();
        $this->comCracha()->post(route('computador.autorizacao.pedir'), ['nome' => 'Recepção']);

        $this->comCracha()->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('Pedido enviado. Aguardando aprovação')
            ->assertSee('Pode deixar esta tela aberta')
            ->assertSee('Pedido feito hoje às 12:00')
            ->assertSee('Recepção')
            ->assertSee('data-situacao-url="'.route('computador.autorizacao.situacao').'"', false);
    }

    public function test_recusado_mostra_quem_recusou_e_pedir_de_novo(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $admin->forceFill(['nome' => 'Ricardo'])->saveQuietly();
        AutorizacaoDeComputadorFactory::new()->doToken($this->token)->create([
            'usuario_id' => $comum->id,
            'situacao' => SituacaoDaAutorizacao::Recusada,
            'decidida_em' => now(),
            'decidida_por_id' => $admin->id,
        ]);

        $this->comCracha()->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('O pedido foi recusado')
            ->assertSee('Ricardo recusou o acesso deste computador em 22/12 às 12:00.')
            ->assertSee('Pedir de novo');
    }

    public function test_encerrado_pela_mudanca_de_prazo_explica_o_motivo(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->token)->create([
            'usuario_id' => $comum->id,
            'situacao' => SituacaoDaAutorizacao::Encerrada,
            'motivo_encerramento' => MotivoDoEncerramento::PrazoAlterado,
        ]);

        $this->comCracha()->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('O Admin mudou o prazo das autorizações: peça de novo.')
            ->assertSee('Pedir autorização');
    }

    public function test_revogado_explica_o_motivo(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->token)->create([
            'usuario_id' => $comum->id,
            'situacao' => SituacaoDaAutorizacao::Encerrada,
            'motivo_encerramento' => MotivoDoEncerramento::Revogada,
        ]);

        $this->comCracha()->get(route('computador.autorizacao'))->assertSee('A autorização deste computador foi revogada.');
    }

    public function test_vencido_explica_o_dia(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->token)->create([
            'usuario_id' => $comum->id,
            'expira_em' => CarbonImmutable::parse('2026-12-22 03:00:00', 'UTC'),
        ]);

        $this->comCracha()->get(route('computador.autorizacao'))->assertSee('A autorização deste computador venceu em 21/12.');
    }

    // ── Situacao (consulta da tela) ───────────────────────────────────────

    public function test_situacao_diz_pendente_e_depois_aprovada(): void
    {
        ['admin' => $admin, 'comum' => $comum] = $this->redeComItem();
        $this->comCracha()->post(route('computador.autorizacao.pedir'));

        // JSON nos testes so leva cookie com `withCredentials` (o `fetch` da tela usa `same-origin`).
        $this->comCracha()->withCredentials()->getJson(route('computador.autorizacao.situacao'))->assertOk()->assertJsonPath('situacao', 'pendente');

        $this->actingAs($admin);
        app(ComputadorAutorizado::class)->aprovar(AutorizacaoDeComputador::query()->sole(), $admin);
        $this->actingAs($comum);

        $this->comCracha()->withCredentials()->getJson(route('computador.autorizacao.situacao'))
            ->assertOk()
            ->assertJsonPath('situacao', 'aprovada')
            ->assertJsonPath('destino', route('computador.autorizacao'));
    }

    public function test_situacao_sem_pedido_diz_nenhuma(): void
    {
        $this->redeComItem();

        $this->getJson(route('computador.autorizacao.situacao'))->assertOk()->assertJsonPath('situacao', 'nenhuma');
    }

    // ── Admin: o link pelo e-mail ─────────────────────────────────────────

    public function test_admin_recebe_o_link_ao_chegar_e_so_uma_vez(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $admin->forceFill(['email' => 'ricardo@empresa.com.br'])->saveQuietly();
        $this->actingAs($admin->fresh());

        $this->comCracha()->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('Confirme este computador pelo seu e-mail')
            ->assertSee('r•••••@empresa.com.br')
            ->assertSee('Reenviar e-mail');
        $this->comCracha()->get(route('computador.autorizacao'))->assertOk();

        Mail::assertSent(ConfirmarComputadorMailable::class, 1);
        Mail::assertSent(ConfirmarComputadorMailable::class, fn (ConfirmarComputadorMailable $m) => $m->hasTo('ricardo@empresa.com.br')
            && str_contains($m->url, '/computador/email/'));
        Mail::assertNotSent(PedidoDeComputadorMailable::class);
        $pedido = AutorizacaoDeComputador::query()->sole();
        $this->assertNotNull($pedido->link_hash);
        $this->assertTrue($pedido->link_expira_em?->equalTo(now()->addMinutes(30)));
    }

    public function test_admin_reenvia_o_link_com_limite(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);
        $this->comCracha()->get(route('computador.autorizacao'));
        $hashAntes = AutorizacaoDeComputador::query()->sole()->link_hash;

        $this->comCracha()->post(route('computador.autorizacao.reenviar'))
            ->assertRedirect(route('computador.autorizacao'))
            ->assertSessionHas('sucesso', 'Enviamos um novo link para o seu e-mail.');
        $this->assertNotSame($hashAntes, AutorizacaoDeComputador::query()->sole()->link_hash);
        Mail::assertSent(ConfirmarComputadorMailable::class, 2);

        $this->comCracha()->post(route('computador.autorizacao.reenviar'))->assertStatus(429);
    }

    public function test_admin_que_descarta_o_cracha_nao_recebe_mais_de_5_links_por_hora(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);

        // Sem cookie a cada visita: cada uma vira um "navegador novo" com pedido novo.
        for ($i = 0; $i < 5; $i++) {
            $this->get(route('computador.autorizacao'))->assertOk();
        }
        $this->get(route('computador.autorizacao'))
            ->assertOk()
            ->assertSee('Você já pediu muitos links. Espere um pouco e confira a caixa de entrada (e o spam).');

        Mail::assertSent(ConfirmarComputadorMailable::class, 5);
    }

    public function test_reenvio_conta_no_mesmo_limite_dos_links(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);
        for ($i = 0; $i < 5; $i++) {
            $this->get(route('computador.autorizacao'))->assertOk();
        }

        $this->comCracha()->post(route('computador.autorizacao.reenviar'))
            ->assertRedirect(route('computador.autorizacao'))
            ->assertSessionHas('erro', 'Você já pediu muitos links. Espere um pouco e confira a caixa de entrada (e o spam).');
        Mail::assertSent(ConfirmarComputadorMailable::class, 5);
    }

    public function test_funcionario_nao_usa_o_reenvio(): void
    {
        $this->redeComItem();

        $this->comCracha()->post(route('computador.autorizacao.reenviar'))->assertForbidden();
        Mail::assertNotSent(ConfirmarComputadorMailable::class);
    }
}
