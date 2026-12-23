<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\{ComputadorAutorizado, ConfirmacaoDeIdentidade};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Seguranca > Computadores e o sino do Admin (spec 2026-12-22, 8.8): pedidos, autorizados e
 * encerrados; aprovar (com "confirme que e voce"), recusar e revogar — so o Admin da rede.
 */
class ComputadoresTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenDoAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->tokenDoAdmin = Str::random(40);
    }

    /** @return array{rede: Rede, empresa: Empresa, admin: Usuario, ana: Usuario} item ligado, logado como o Admin num navegador autorizado */
    private function redeComItem(string $sufixo = 'a'): array
    {
        $contexto = $this->criarRede($sufixo);
        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        $contexto['usuario']->forceFill(['nome' => 'Marta'])->saveQuietly();
        $ana = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $ana->forceFill(['nome' => 'Ana Souza'])->saveQuietly();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->tokenDoAdmin)
            ->create(['usuario_id' => $contexto['usuario']->id, 'nome' => 'Escritório']);
        $this->actingAs($contexto['usuario']->fresh());
        session(['empresas_atuais' => [$contexto['empresa']->id]]);

        return ['rede' => $contexto['rede'], 'empresa' => $contexto['empresa'], 'admin' => $contexto['usuario']->fresh(), 'ana' => $ana->fresh()];
    }

    private function comoAdmin(): static
    {
        return $this->withCookie(ComputadorAutorizado::COOKIE, $this->tokenDoAdmin);
    }

    private function pedidoDe(Usuario $usuario, array $atributos = []): AutorizacaoDeComputador
    {
        return AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $usuario->id, 'nome' => 'Recepção', ...$atributos]);
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_admin_ve_os_pedidos_com_os_botoes(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $this->pedidoDe($ana);

        $this->comoAdmin()->get(route('seguranca.computadores'))
            ->assertOk()
            ->assertSee('Cada autorização vale por 3 meses.')
            ->assertSee('Ana Souza')
            ->assertSee('Recepção')
            ->assertSee('Aprovar')
            ->assertSee('Recusar');
    }

    public function test_admin_ve_os_autorizados_com_o_prazo_e_o_revogar(): void
    {
        ['ana' => $ana, 'admin' => $admin] = $this->redeComItem();
        AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create([
            'usuario_id' => $ana->id,
            'nome' => 'Caixa',
            'expira_em' => CarbonImmutable::parse('2027-01-06 03:00:00', 'UTC'),
        ]);

        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'autorizados']))
            ->assertOk()
            ->assertSee('Caixa')
            ->assertSee('05/01/2027')
            ->assertSee('vence em 14 dias')
            ->assertSee('Revogar')
            ->assertSee('Escritório')
            ->assertSee('Este computador');
    }

    public function test_admin_ve_os_encerrados_com_o_motivo(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $this->pedidoDe($ana, ['situacao' => SituacaoDaAutorizacao::Encerrada, 'motivo_encerramento' => MotivoDoEncerramento::PrazoAlterado, 'encerrada_em' => now()]);

        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'encerrados']))
            ->assertOk()
            ->assertSee('Cancelado pela mudança de prazo');
    }

    public function test_pedido_de_pessoa_excluida_ou_desativada_nao_aparece_e_a_tela_nao_quebra(): void
    {
        ['ana' => $ana, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $beto = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $beto->forceFill(['nome' => 'Beto Desativado', 'ativo' => false])->saveQuietly();
        $this->pedidoDe($beto);
        $carla = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $carla->forceFill(['nome' => 'Carla Suspensa', 'suspenso_em' => now()])->saveQuietly();
        $this->pedidoDe($carla);
        $this->pedidoDe($ana);
        $ana->delete();

        $this->comoAdmin()->get(route('seguranca.computadores'))
            ->assertOk()
            ->assertDontSee('Ana Souza')
            ->assertDontSee('Beto Desativado')
            ->assertDontSee('Carla Suspensa')
            ->assertSee('Nenhum pedido esperando');
    }

    public function test_pedido_de_admin_nao_aparece_para_outro_admin(): void
    {
        ['rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $outroAdmin = $this->criarUsuarioComum($rede, $empresa, PerfilAcesso::ADMIN);
        $outroAdmin->forceFill(['nome' => 'Carla Admin'])->saveQuietly();
        $this->pedidoDe($outroAdmin);

        $this->comoAdmin()->get(route('seguranca.computadores'))->assertOk()->assertDontSee('Carla Admin');
    }

    // ── Acoes ─────────────────────────────────────────────────────────────

    public function test_aprovar_exige_confirmar_que_e_voce(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);
        ['ana' => $ana] = $this->redeComItem();
        $pedido = $this->pedidoDe($ana);

        $this->comoAdmin()->post(route('seguranca.computadores.aprovar', $pedido))->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);

        $this->comoAdmin()->withSession([
            ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp,
            ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR => 'codigo',
        ])->post(route('seguranca.computadores.aprovar', $pedido))
            ->assertRedirect()
            ->assertSessionHas('sucesso', 'Computador de Ana Souza autorizado até 22/03/2027.');
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $pedido->refresh()->situacao);
    }

    public function test_recusar_grava_e_avisa(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $pedido = $this->pedidoDe($ana);

        $this->comoAdmin()->post(route('seguranca.computadores.recusar', $pedido))
            ->assertRedirect()
            ->assertSessionHas('sucesso', 'Pedido de Ana Souza recusado.');
        $this->assertSame(SituacaoDaAutorizacao::Recusada, $pedido->refresh()->situacao);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RecusouComputador->value)->count());
    }

    /** A tentativa de decidir sem poder diz, na trilha, o que e de quem (e nao o nome tecnico da rota). */
    public function test_tentativa_negada_cita_o_pedido_na_trilha(): void
    {
        ['ana' => $ana, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $pedido = $this->pedidoDe($ana);
        $colega = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $colega->forceFill(['nome' => 'Carlos'])->saveQuietly();
        $token = Str::random(40);
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($token)->create(['usuario_id' => $colega->id]);

        $this->actingAs($colega->fresh())->withCookie(ComputadorAutorizado::COOKIE, $token)
            ->post(route('seguranca.computadores.recusar', $pedido))->assertForbidden();

        $negada = Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::AcaoNegada->value)->get();
        $this->assertSame(
            "Carlos tentou recusar o pedido de computador #{$pedido->id} de Ana Souza, sem permissão",
            app(Narrador::class)->narrar($negada, (int) $rede->id)->sole()->frase,
        );
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_revogar_grava_e_avisa(): void
    {
        ['ana' => $ana, 'admin' => $admin] = $this->redeComItem();
        $autorizada = AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $ana->id]);

        $this->comoAdmin()->post(route('seguranca.computadores.revogar', $autorizada))
            ->assertRedirect()
            ->assertSessionHas('sucesso', 'Computador de Ana Souza revogado. Na próxima ação, ele pede autorização de novo.');
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $autorizada->refresh()->situacao);
    }

    public function test_revogar_computador_de_pessoa_excluida_fica_na_trilha(): void
    {
        ['ana' => $ana, 'admin' => $admin] = $this->redeComItem();
        $autorizada = AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $ana->id]);
        $ana->delete();

        $this->comoAdmin()->post(route('seguranca.computadores.revogar', $autorizada))->assertSessionHas('sucesso');

        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $autorizada->refresh()->situacao);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RevogouComputador->value)->count());
    }

    public function test_aba_encerrados_mostra_e_ordena_a_vencida_pelo_vencimento(): void
    {
        ['ana' => $ana, 'admin' => $admin] = $this->redeComItem();
        // Recusada ha 10 dias; aprovada em setembro que venceu na virada de ontem para hoje.
        $this->pedidoDe($ana, ['nome' => 'Recusado antes', 'situacao' => SituacaoDaAutorizacao::Recusada, 'decidida_em' => now()->subDays(10)]);
        AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create([
            'usuario_id' => $ana->id,
            'nome' => 'Venceu agora',
            'decidida_em' => CarbonImmutable::parse('2026-09-22 13:00:00', 'UTC'),
            'expira_em' => CarbonImmutable::parse('2026-12-22 03:00:00', 'UTC'),
        ]);

        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'encerrados']))
            ->assertOk()
            ->assertSeeInOrder(['Venceu agora', 'Venceu o prazo', 'hoje, 00:00', 'Recusado antes'])
            ->assertDontSee('22/09/2026');
    }

    public function test_aba_autorizados_diz_vence_hoje_e_vence_amanha(): void
    {
        ['ana' => $ana, 'admin' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        // Hoje e 22/12 (Sao Paulo): vale ate hoje = expira na virada para 23/12; ate amanha = 24/12.
        AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $ana->id, 'expira_em' => CarbonImmutable::parse('2026-12-23 03:00:00', 'UTC')]);
        AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $this->criarUsuarioComum($rede, $empresa)->id, 'expira_em' => CarbonImmutable::parse('2026-12-24 03:00:00', 'UTC')]);

        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'autorizados']))
            ->assertOk()
            ->assertSee('vence hoje')
            ->assertSee('vence amanhã')
            ->assertDontSee('vence em 0 dias');
    }

    public function test_nao_revoga_o_proprio_navegador_em_uso(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $propria = AutorizacaoDeComputador::query()->where('usuario_id', $admin->id)->sole();

        $this->comoAdmin()->post(route('seguranca.computadores.revogar', $propria))
            ->assertRedirect()
            ->assertSessionHas('erro', ComputadorAutorizado::MSG_PROPRIO_NAVEGADOR);
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $propria->refresh()->situacao);
    }

    public function test_nao_aprova_pedido_de_pessoa_desativada_ou_suspensa_mas_recusa(): void
    {
        ['ana' => $ana, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $desativada = $this->pedidoDe($ana);
        $ana->forceFill(['ativo' => false])->saveQuietly();
        $beto = $this->criarUsuarioComum($rede, $empresa);
        $beto->forceFill(['suspenso_em' => now()])->saveQuietly();
        $suspenso = $this->pedidoDe($beto);
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp, ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_POR => 'codigo']);

        foreach ([$desativada, $suspenso] as $pedido) {
            $this->comoAdmin()->post(route('seguranca.computadores.aprovar', $pedido))
                ->assertRedirect()
                ->assertSessionHas('erro', ComputadorAutorizado::MSG_PESSOA_FORA);
            $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
        }

        // Recusar continua possivel: e faxina, nao da acesso.
        $this->comoAdmin()->post(route('seguranca.computadores.recusar', $desativada))->assertSessionHas('sucesso');
        $this->assertSame(SituacaoDaAutorizacao::Recusada, $desativada->refresh()->situacao);
    }

    public function test_aprovar_o_que_ja_foi_decidido_avisa_sem_quebrar(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $pedido = $this->pedidoDe($ana, ['situacao' => SituacaoDaAutorizacao::Recusada]);

        $this->comoAdmin()->post(route('seguranca.computadores.aprovar', $pedido))
            ->assertRedirect()
            ->assertSessionHas('erro', ComputadorAutorizado::MSG_JA_DECIDIDO);
    }

    public function test_sino_devolve_o_total_de_computadores(): void
    {
        ['ana' => $ana, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $this->pedidoDe($ana);
        $this->pedidoDe($this->criarUsuarioComum($rede, $empresa));

        $this->comoAdmin()->withCredentials()->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 2, 'computadores' => 2]);
    }

    // ── Sino e menu ───────────────────────────────────────────────────────

    public function test_sino_mostra_os_pedidos_ao_admin(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $this->pedidoDe($ana);

        $this->comoAdmin()->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-sino-computadores', false)
            ->assertSee('Pedidos de acesso')
            ->assertSee('Ana Souza')
            ->assertSee('quer usar o sistema num computador novo')
            ->assertSee('Ver todos os pedidos')
            ->assertSee(route('seguranca.computadores'), false);
    }

    public function test_navegador_barrado_nao_ve_o_sino_nem_o_contador_na_confirmacao_de_identidade(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);
        ['ana' => $ana] = $this->redeComItem();
        $this->pedidoDe($ana);

        // Sem o cracha: a barreira libera so `identidade.*`, e o layout dela nao mostra os pedidos.
        $this->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertDontSee('data-sino-computadores', false)
            ->assertDontSee('data-contador-menu', false)
            ->assertDontSee('Ana Souza');

        // Com o cracha autorizado, o contador do menu volta; o sino, nunca nas telas de
        // identidade (a consulta dele recebe 423 com a confirmacao exigida e nao pode recarregar a tela).
        $this->comoAdmin()->get(route('identidade.confirmar'))
            ->assertOk()
            ->assertDontSee('data-sino-computadores', false)
            ->assertSee('data-contador-menu', false);
        $this->comoAdmin()->get(route('dashboard'))->assertOk()->assertSee('data-sino-computadores', false);
    }

    public function test_comum_nao_ve_o_sino_nem_o_menu(): void
    {
        ['ana' => $ana] = $this->redeComItem();
        $this->pedidoDe($ana);
        $token = Str::random(40);
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($token)->create(['usuario_id' => $ana->id]);
        $this->actingAs($ana);

        $this->withCookie(ComputadorAutorizado::COOKIE, $token)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-sino-computadores', false)
            ->assertDontSee(route('seguranca.computadores'), false);
    }

    // ── Alcada e isolamento ───────────────────────────────────────────────

    public function test_comum_recebe_403_em_tudo(): void
    {
        ['ana' => $ana, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $colega = $this->criarUsuarioComum($rede, $empresa);
        $pedido = $this->pedidoDe($colega);
        $token = Str::random(40);
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($token)->create(['usuario_id' => $ana->id]);
        $this->actingAs($ana);
        $comCracha = fn () => $this->withCookie(ComputadorAutorizado::COOKIE, $token);

        $comCracha()->get(route('seguranca.computadores'))->assertForbidden();
        $comCracha()->post(route('seguranca.computadores.aprovar', $pedido))->assertForbidden();
        $comCracha()->post(route('seguranca.computadores.recusar', $pedido))->assertForbidden();
        $daColega = AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $colega->id]);
        $comCracha()->post(route('seguranca.computadores.revogar', $daColega))->assertForbidden();
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $daColega->refresh()->situacao);
        $comCracha()->withCredentials()->getJson(route('sino.pendencias'))->assertForbidden();
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);
    }

    public function test_admin_de_outra_rede_nao_ve_nem_decide(): void
    {
        ['ana' => $anaA] = $this->redeComItem('a');
        $pedidoA = $this->pedidoDe($anaA);
        auth()->logout();
        $this->redeComItem('b');

        $this->comoAdmin()->get(route('seguranca.computadores'))->assertOk()->assertDontSee('Ana Souza');
        $this->comoAdmin()->withCredentials()->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 0, 'computadores' => 0]);
        $this->comoAdmin()->get(route('dashboard'))->assertOk()->assertDontSee('Ana Souza');
        $this->comoAdmin()->post(route('seguranca.computadores.aprovar', $pedidoA->id))->assertNotFound();
        $this->comoAdmin()->post(route('seguranca.computadores.recusar', $pedidoA->id))->assertNotFound();
        $this->comoAdmin()->post(route('seguranca.computadores.revogar', $pedidoA->id))->assertNotFound();
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedidoA->refresh()->situacao);
    }

    public function test_abas_autorizados_e_encerrados_nao_mostram_outra_rede(): void
    {
        ['ana' => $anaA, 'admin' => $adminA] = $this->redeComItem('a');
        AutorizacaoDeComputadorFactory::new()->aprovada($adminA)->create(['usuario_id' => $anaA->id, 'nome' => 'Balcão da A']);
        $this->pedidoDe($anaA, ['nome' => 'Sala da A', 'situacao' => SituacaoDaAutorizacao::Recusada]);
        auth()->logout();
        $this->redeComItem('b');

        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'autorizados']))->assertOk()->assertDontSee('Balcão da A');
        $this->comoAdmin()->get(route('seguranca.computadores', ['aba' => 'encerrados']))->assertOk()->assertDontSee('Sala da A');
    }
}
