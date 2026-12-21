<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Exceptions\NegocioException;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, ConfirmacaoDeIdentidade, RespostaDoApp, SuspensaoDeConta};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Event, Exceptions, Gate, Log, Mail, Route};
use Illuminate\Testing\TestResponse;
use Ricardo07g\GuardaBot\{Contexto, Decisao, NivelDeRisco};
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Politica de resposta aos eventos do GuardaBot (parte 2, fase B): usuario comum em
 * risco alto e suspenso; Admin nunca e suspenso, confirma a identidade; os Admins da
 * rede sao avisados. Observar (evento ou modo) nunca age.
 *
 * As rotas aqui sao de teste: `/_teste/disparar` emite o evento dentro da requisicao
 * do usuario; `/_teste/area-logada` tem o `guarda-bot.sessao` de verdade (a ligacao nas
 * rotas reais e da Task 7); `/_teste/logada` e a area logada sem o pacote.
 */
class PoliticaDeRespostaTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAGEM_SUSPENSO = 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['guarda-bot.area_logada.modo' => 'ativo']);
        Mail::fake();

        Route::middleware('web')->get('/_teste/disparar', function (Request $request) {
            event(new AutomacaoSuspeita(
                NivelDeRisco::from((string) $request->query('nivel', 'alto')),
                ['automacao_declarada' => 100],
                Contexto::de($request),
                $request->boolean('observacao'),
            ));

            return 'ok';
        });

        $logada = ['web', 'auth', 'auth.session', 'verificar.conta'];
        Route::middleware($logada)->get('/_teste/logada', fn () => 'ok');
        Route::middleware([...$logada, 'guarda-bot.sessao'])->get('/_teste/area-logada', fn () => 'ok');

        $resposta = fn (Request $request) => app(RespostaADecisao::class)->responder(
            $request,
            Decisao::from((string) $request->query('decisao', Decisao::ExigirVerificacao->value)),
            NivelDeRisco::Medio,
        ) ?? response('seguiu');
        Route::middleware(['web', 'auth'])->get('/_teste/resposta', $resposta);
        Route::middleware(['web', 'auth'])->get('/_teste/resposta-livre', $resposta)->name('identidade.teste-livre');
    }

    private function disparar(string $nivel = 'alto', bool $observacao = false): TestResponse
    {
        return $this->get('/_teste/disparar?nivel='.$nivel.($observacao ? '&observacao=1' : ''))->assertOk();
    }

    /** @return Collection<int, AvisoDeSegurancaMailable> */
    private function avisos(TipoAviso $tipo, ?string $para = null): Collection
    {
        return Mail::sent(AvisoDeSegurancaMailable::class, fn ($m) => $m->tipo === $tipo && ($para === null || $m->hasTo($para)));
    }

    /** @return array{0: array{rede: Rede, empresa: Empresa, usuario: Usuario}, 1: Usuario} */
    private function logarComum(string $sufixo = 'a'): array
    {
        // A rede nova nasce sem ninguem logado: com alguem de outra rede logado, criar o
        // perfil da rede nova e recusado (PerfilAcesso, ADR-0025).
        if (auth()->check()) {
            auth()->logout();
        }

        $ctx = $this->criarRede($sufixo);
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $this->actingAs($comum);

        return [$ctx, $comum];
    }

    /** @return array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    private function logarAdmin(string $sufixo = 'a'): array
    {
        $ctx = $this->criarRede($sufixo);
        $this->actingAs($ctx['usuario']);

        return $ctx;
    }

    private function confirmacaoExigida(): bool
    {
        return (bool) session(ConfirmacaoDeIdentidade::CHAVE_EXIGIDA, false);
    }

    // ---------------------------------------------------------------- observar

    public function test_evento_de_observacao_so_registra(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        [, $comum] = $this->logarComum();

        $this->disparar(observacao: true);

        $this->assertFalse($comum->refresh()->estaSuspenso());
        Mail::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(fn ($mensagem, $ctx) => is_array($ctx)
            && ($ctx['nivel'] ?? null) === 'alto'
            && ($ctx['motivos'] ?? null) === ['automacao_declarada']
            && ($ctx['usuario_id'] ?? null) === $comum->id
            && ($ctx['observacao'] ?? null) === true
            && isset($ctx['rota']));

        $admin = $this->logarAdmin('b')['usuario'];
        $this->disparar(observacao: true);
        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertFalse($this->confirmacaoExigida());
        Mail::assertNothingSent();
    }

    public function test_modo_observar_nunca_suspende(): void
    {
        config(['guarda-bot.area_logada.modo' => 'observar']);
        [, $comum] = $this->logarComum();

        // O evento chega sem a marca de observacao, mas o modo da area logada manda.
        $this->disparar();
        $this->assertFalse($comum->refresh()->estaSuspenso());

        // Ponta a ponta: o pacote em observar registra e deixa seguir.
        $this->withHeader('User-Agent', 'curl/8.5.0')->get('/_teste/area-logada')->assertOk()->assertSee('ok');
        $this->get('/_teste/logada')->assertOk();
        $this->assertFalse($comum->refresh()->estaSuspenso());

        $admin = $this->logarAdmin('b')['usuario'];
        $this->disparar();
        $this->assertFalse($this->confirmacaoExigida());
        $this->assertFalse($admin->refresh()->estaSuspenso());

        Mail::assertNothingSent();
    }

    public function test_modo_desligado_nunca_suspende(): void
    {
        config(['guarda-bot.area_logada.modo' => 'desligado']);
        [, $comum] = $this->logarComum();

        $this->disparar();

        $this->assertFalse($comum->refresh()->estaSuspenso());
        Mail::assertNothingSent();
    }

    // ---------------------------------------------------------------- comum x Admin

    public function test_alto_em_usuario_comum_suspende_e_avisa_os_admins_da_rede(): void
    {
        [$ctx, $comum] = $this->logarComum();
        $outroAdmin = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');

        $this->disparar();

        $comum->refresh();
        $this->assertTrue($comum->estaSuspenso());
        $this->assertSame('automacao', $comum->motivo_suspensao);

        foreach ([$ctx['usuario'], $outroAdmin] as $admin) {
            $aviso = $this->avisos(TipoAviso::UsuarioSuspenso, $admin->email)->sole();
            $this->assertSame($comum->nome, $aviso->detalhes['usuario']);
            $this->assertSame(route('usuarios.edit', $comum), $aviso->detalhes['link']);
        }
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($comum->email));

        // Na proxima requisicao a sessao cai, com a mensagem generica.
        $this->get('/_teste/logada')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => self::MENSAGEM_SUSPENSO]);
        $this->assertGuest();
    }

    public function test_alto_em_admin_nao_suspende_exige_confirmacao_e_avisa(): void
    {
        $ctx = $this->logarAdmin();
        $admin = $ctx['usuario'];
        $outroAdmin = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');

        $this->disparar();

        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertTrue($this->confirmacaoExigida());
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $outroAdmin->email));
        $this->assertCount(0, $this->avisos(TipoAviso::UsuarioSuspenso));

        // Toda a area logada pede a confirmacao (tela e JSON); a sessao continua.
        $this->get('/_teste/logada')->assertRedirect(route('identidade.confirmar'));
        $this->getJson('/_teste/logada')
            ->assertStatus(423)
            ->assertJson([
                'message' => 'Confirme sua identidade para continuar.',
                'confirmar_url' => route('identidade.confirmar'),
            ]);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_de_outra_sessao_nao_tem_a_confirmacao_exigida_nesta(): void
    {
        $admin = $this->logarAdmin()['usuario'];

        // Evento com o hash de outra sessao (ex.: outro aparelho do mesmo Admin).
        Route::middleware('web')->get('/_teste/disparar-outra-sessao', function (Request $request) {
            event(new AutomacaoSuspeita(NivelDeRisco::Alto, ['automacao_declarada' => 100], new Contexto($request->user()?->getAuthIdentifier(), str_repeat('0', 32), 'teste'), false));

            return 'ok';
        });

        $this->get('/_teste/disparar-outra-sessao')->assertOk();

        $this->assertFalse($this->confirmacaoExigida());
        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
    }

    public function test_admin_confirmado_volta_a_navegar(): void
    {
        $admin = $this->logarAdmin()['usuario'];
        $this->withHeader('User-Agent', 'curl/8.5.0');
        // Mesma sessao em todas as requisicoes, como no navegador: o cliente de teste nao
        // reaproveita o cookie, e sessao nova e janela de risco nova (o evento dispararia de novo).
        $this->withCookie((string) config('session.cookie'), str_repeat('a', 40));

        // O robo declarado leva a sessao do Admin ao alto: confirmacao, nunca suspensao.
        $this->get('/_teste/area-logada')->assertRedirect(route('identidade.confirmar'));
        $this->get('/_teste/logada')->assertRedirect(route('identidade.confirmar'));
        $this->get(route('identidade.confirmar'))->assertOk();

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertRedirect(url('/_teste/logada'));

        // O sinal continua (mesmo UA), mas a confirmacao vale pela janela.
        $this->get('/_teste/area-logada')->assertOk()->assertSee('ok');
        $this->get('/_teste/logada')->assertOk();
        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertAuthenticatedAs($admin);
    }

    public function test_medio_nao_suspende(): void
    {
        [, $comum] = $this->logarComum();
        $this->disparar('medio');
        $this->assertFalse($comum->refresh()->estaSuspenso());

        $this->logarAdmin('b');
        $this->disparar('medio');
        $this->assertFalse($this->confirmacaoExigida());

        Mail::assertNothingSent();
    }

    public function test_evento_sem_usuario_nao_faz_nada(): void
    {
        $ctx = $this->criarRede('a');
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);

        $this->disparar();

        $this->assertFalse($comum->refresh()->estaSuspenso());
        $this->assertFalse($ctx['usuario']->refresh()->estaSuspenso());
        Mail::assertNothingSent();
    }

    public function test_falha_na_trilha_nao_cancela_a_suspensao_nem_o_aviso(): void
    {
        [$ctx, $comum] = $this->logarComum();
        Atividade::creating(fn () => throw new \RuntimeException('trilha fora do ar'));

        $this->disparar();

        $this->assertTrue($comum->refresh()->estaSuspenso());
        $this->assertCount(1, $this->avisos(TipoAviso::UsuarioSuspenso, $ctx['usuario']->email));
    }

    public function test_falha_na_trilha_nao_cancela_a_confirmacao_exigida_do_admin(): void
    {
        $admin = $this->logarAdmin()['usuario'];
        Atividade::creating(fn () => throw new \RuntimeException('trilha fora do ar'));

        $this->disparar();

        $this->assertTrue($this->confirmacaoExigida());
        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
    }

    public function test_volume_ativo_com_area_logada_em_observar_so_escreve_a_trilha(): void
    {
        config(['guarda-bot.volume.modo' => 'ativo', 'guarda-bot.area_logada.modo' => 'observar']);
        [, $comum] = $this->logarComum();

        $this->disparar();

        $this->assertFalse($comum->refresh()->estaSuspenso());
        $this->assertSame(1, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::AutomacaoDetectada->value)->count());

        $admin = $this->logarAdmin('b')['usuario'];
        $this->disparar();
        $this->assertFalse($this->confirmacaoExigida());
        $this->assertFalse($admin->refresh()->estaSuspenso());
        Mail::assertNothingSent();
    }

    public function test_evento_sem_usuario_nao_escreve_trilha(): void
    {
        $this->criarRede('a');
        $antes = Atividade::withoutGlobalScopes()->count();

        $this->disparar();

        $this->assertSame($antes, Atividade::withoutGlobalScopes()->count());
    }

    public function test_evento_fora_de_requisicao_nao_exige_confirmacao_nem_quebra(): void
    {
        $admin = $this->criarRede('a')['usuario'];

        event(new AutomacaoSuspeita(NivelDeRisco::Alto, ['automacao_declarada' => 100], new Contexto($admin->id, null, 'fila'), false));

        $this->assertFalse($admin->refresh()->estaSuspenso());
    }

    public function test_segundo_evento_alto_nao_duplica_o_aviso(): void
    {
        $admin = $this->logarAdmin()['usuario'];

        $this->disparar();
        $this->disparar();

        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
        $this->assertTrue($this->confirmacaoExigida());

        // Comum ja suspenso: suspender de novo nao avisa de novo.
        [, $comum] = $this->logarComum('b');
        $this->disparar();
        $this->disparar();
        $this->assertTrue($comum->refresh()->estaSuspenso());
        $this->assertCount(1, $this->avisos(TipoAviso::UsuarioSuspenso));
    }

    public function test_aviso_nao_cruza_rede(): void
    {
        $b = $this->criarRede('b');

        [$a] = $this->logarComum('a');
        $this->disparar();

        $this->logarAdmin('c');
        $this->disparar();

        $this->assertCount(1, $this->avisos(TipoAviso::UsuarioSuspenso, $a['usuario']->email));
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($b['usuario']->email));
        $this->assertCount(0, $this->avisos(TipoAviso::AutomacaoAlta, $a['usuario']->email));
    }

    // ---------------------------------------------------------------- estouro da confirmacao

    private function estourarConfirmacao(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada']);
        }
        $this->assertGuest();
    }

    public function test_estourar_a_confirmacao_suspende_o_usuario_comum(): void
    {
        [$ctx, $comum] = $this->logarComum();

        $this->estourarConfirmacao();

        $comum->refresh();
        $this->assertTrue($comum->estaSuspenso());
        $this->assertSame('confirmacao_estourada', $comum->motivo_suspensao);
        $aviso = $this->avisos(TipoAviso::UsuarioSuspenso, $ctx['usuario']->email)->sole();
        $this->assertSame(route('usuarios.edit', $comum), $aviso->detalhes['link']);
    }

    /**
     * O 5o erro suspende o usuario comum (area logada ativa) e bloqueia a conta: a tela diz o que
     * vale de verdade — a suspensao, que so o Admin desfaz —, nao o horario do bloqueio.
     */
    public function test_usuario_comum_suspenso_no_estouro_ve_a_mensagem_da_suspensao(): void
    {
        [, $comum] = $this->logarComum();

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada']);
        }

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'errada'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', self::MENSAGEM_SUSPENSO);

        $this->assertGuest();
        $this->assertTrue($comum->refresh()->estaSuspenso());
        $this->assertTrue($comum->estaBloqueado());
    }

    public function test_estourar_a_confirmacao_nao_suspende_o_admin_e_avisa(): void
    {
        $admin = $this->logarAdmin()['usuario'];

        $this->estourarConfirmacao();

        $this->assertFalse($admin->refresh()->estaSuspenso());
        $this->assertCount(1, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
    }

    public function test_estourar_a_confirmacao_em_observar_so_encerra_a_sessao(): void
    {
        config(['guarda-bot.area_logada.modo' => 'observar']);
        [, $comum] = $this->logarComum();

        $this->estourarConfirmacao();

        $this->assertFalse($comum->refresh()->estaSuspenso());
        // Nenhum aviso da resposta a automacao; so o do bloqueio da conta (5 erros), que e outra regra.
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => in_array($m->tipo, [TipoAviso::UsuarioSuspenso, TipoAviso::AutomacaoAlta], true));
        $this->assertTrue($comum->estaBloqueado());
    }

    // ---------------------------------------------------------------- resposta do app ao pacote

    public function test_app_troca_a_resposta_padrao_do_pacote(): void
    {
        $this->assertInstanceOf(RespostaDoApp::class, app(RespostaADecisao::class));
    }

    public function test_resposta_do_app_pede_confirmacao_em_json_e_em_tela(): void
    {
        $this->logarAdmin();

        $this->get('/_teste/resposta')->assertRedirect(route('identidade.confirmar'));
        $this->assertSame(url('/_teste/resposta'), session(ConfirmacaoDeIdentidade::CHAVE_DESTINO));

        $this->getJson('/_teste/resposta')
            ->assertStatus(423)
            ->assertJson([
                'message' => 'Confirme sua identidade para continuar.',
                'confirmar_url' => route('identidade.confirmar'),
            ]);

        // Recusar e permitir ficam com o pacote (null: a recusa usa a resposta padrao).
        $this->get('/_teste/resposta?decisao=recusar')->assertOk()->assertSee('seguiu');
        $this->get('/_teste/resposta?decisao=permitir')->assertOk()->assertSee('seguiu');
    }

    public function test_resposta_do_app_deixa_passar_quem_ja_confirmou(): void
    {
        $this->logarAdmin();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp]);

        $this->get('/_teste/resposta')->assertOk()->assertSee('seguiu');
    }

    public function test_resposta_do_app_nunca_pede_confirmacao_nas_rotas_livres(): void
    {
        $this->logarAdmin();

        $this->get('/_teste/resposta-livre')->assertOk()->assertSee('seguiu');
    }

    public function test_confirmacao_exigida_libera_a_tela_o_logout_e_a_verificacao_de_email(): void
    {
        $this->logarAdmin();
        $this->disparar();

        $this->get(route('identidade.confirmar'))->assertOk();
        $this->get(route('verificacao.aviso'))->assertRedirect(route('dashboard'));
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_confirmacao_exigida_cai_quando_o_modo_sai_do_ativo(): void
    {
        $this->logarAdmin();
        $this->disparar();
        $this->get('/_teste/logada')->assertRedirect(route('identidade.confirmar'));

        config(['guarda-bot.area_logada.modo' => 'observar']);

        $this->get('/_teste/logada')->assertOk();
    }

    // ---------------------------------------------------------------- ponta a ponta

    public function test_ponta_a_ponta_robo_na_area_logada_em_modo_ativo(): void
    {
        [$ctx, $comum] = $this->logarComum();

        // A requisicao que suspende ja encerra a sessao, com a mensagem generica.
        $this->withHeader('User-Agent', 'curl/8.5.0')
            ->get('/_teste/area-logada')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => self::MENSAGEM_SUSPENSO]);
        $this->assertGuest();

        $comum->refresh();
        $this->assertTrue($comum->estaSuspenso());
        $this->assertSame('automacao', $comum->motivo_suspensao);
        $this->assertCount(1, $this->avisos(TipoAviso::UsuarioSuspenso, $ctx['usuario']->email));

        // E nao volta: o login de quem esta suspenso e recusado.
        $this->post(route('login'), ['email' => $comum->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => self::MENSAGEM_SUSPENSO]);
        $this->assertGuest();
    }

    /**
     * O ouvinte suspende uma instancia nova do usuario; a da requisicao continua "ativa". A
     * resposta do app confere no banco: a requisicao que suspendeu nao e servida, nem com a
     * confirmacao ainda valida.
     */
    public function test_requisicao_que_suspende_nao_e_servida_mesmo_com_a_confirmacao_valida(): void
    {
        [, $comum] = $this->logarComum();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp]);

        $this->withHeader('User-Agent', 'curl/8.5.0')
            ->get('/_teste/area-logada')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => self::MENSAGEM_SUSPENSO]);

        $this->assertGuest();
        $this->assertTrue($comum->refresh()->estaSuspenso());
    }

    public function test_requisicao_json_que_suspende_recebe_401(): void
    {
        $this->logarComum();
        $this->withSession([ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM => now()->timestamp]);

        $this->withHeader('User-Agent', 'curl/8.5.0')
            ->getJson('/_teste/area-logada')
            ->assertStatus(401)
            ->assertJson(['message' => self::MENSAGEM_SUSPENSO]);

        $this->assertGuest();
    }

    // ---------------------------------------------------------------- gate da reativacao (Task 5)

    public function test_gate_de_reativacao_so_admin_da_mesma_rede_e_nunca_a_si_mesmo(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $comumA = $this->criarUsuarioComum($a['rede'], $a['empresa']);
        $outroComumA = $this->criarUsuarioComum($a['rede'], $a['empresa']);

        $this->assertTrue(Gate::forUser($a['usuario'])->allows('reativar-usuario', $comumA));
        $this->assertFalse(Gate::forUser($a['usuario'])->allows('reativar-usuario', $a['usuario']));
        $this->assertFalse(Gate::forUser($b['usuario'])->allows('reativar-usuario', $comumA));
        $this->assertFalse(Gate::forUser($outroComumA)->allows('reativar-usuario', $comumA));
    }

    // ---------------------------------------------------------------- quem e Admin

    /**
     * Perfil de rede chamado "Admin" (gravado por fora do model: backfill, SQL manual) dado a
     * uma pessoa da rede. Pelo nome (`hasRole`), ela passaria por Admin.
     */
    private function comPerfilDeRedeChamadoAdmin(Rede $rede, Usuario $usuario): Usuario
    {
        $perfilId = DB::table('roles')->where('rede_id', $rede->id)->where('name', PerfilAcesso::ADMIN)->value('id')
            ?? DB::table('roles')->insertGetId([
                'name' => PerfilAcesso::ADMIN,
                'guard_name' => 'web',
                'rede_id' => $rede->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        DB::table('model_has_roles')->where('model_type', $usuario->getMorphClass())->where('model_id', $usuario->id)->delete();
        DB::table('model_has_roles')->insert(['role_id' => $perfilId, 'model_type' => $usuario->getMorphClass(), 'model_id' => $usuario->id]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $usuario->fresh();
    }

    public function test_perfil_de_rede_com_o_nome_do_admin_nao_conta_como_admin(): void
    {
        $ctx = $this->criarRede('a');

        // Pelo model, o nome e reservado ao perfil de sistema em qualquer grafia (ADR-0025)...
        $this->assertThrows(
            fn () => PerfilAcesso::create(['name' => PerfilAcesso::ADMIN, 'rede_id' => $ctx['rede']->id, 'guard_name' => 'web']),
            NegocioException::class,
        );

        // ...mas uma linha gravada por fora dele nao pode valer como o Admin.
        $falso = $this->comPerfilDeRedeChamadoAdmin($ctx['rede'], $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']));
        $outroFalso = $this->comPerfilDeRedeChamadoAdmin($ctx['rede'], $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']));
        $this->assertTrue($falso->hasRole(PerfilAcesso::ADMIN), 'pelo nome, o perfil de rede passaria por Admin');

        $this->actingAs($falso);
        $this->get(route('identidade.confirmar'))->assertOk()->assertDontSee('Ligar o 2FA');
        $this->disparar();

        // Suspenso como qualquer usuario comum, e o aviso vai so para o Admin de verdade.
        $this->assertTrue($falso->refresh()->estaSuspenso());
        $this->assertFalse($this->confirmacaoExigida());
        $this->assertCount(1, $this->avisos(TipoAviso::UsuarioSuspenso, $ctx['usuario']->email));
        Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($outroFalso->email));
        $this->assertFalse(Gate::forUser($outroFalso)->allows('reativar-usuario', $falso));
        $this->assertTrue(Gate::forUser($ctx['usuario'])->allows('reativar-usuario', $falso));
    }

    // ---------------------------------------------------------------- falha de infraestrutura

    public function test_falha_de_infraestrutura_no_ouvinte_nao_derruba_a_requisicao(): void
    {
        Exceptions::fake();
        $this->mock(AvisosDeSeguranca::class)
            ->shouldReceive('avisarAdminsDaRede')
            ->andThrow(new \RuntimeException('provedor fora'));
        [, $comum] = $this->logarComum();

        $this->disparar();

        $this->assertTrue($comum->refresh()->estaSuspenso());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'provedor fora');
    }

    public function test_falha_no_ouvinte_do_estouro_nao_impede_o_logout(): void
    {
        Exceptions::fake();
        $this->mock(SuspensaoDeConta::class)
            ->shouldReceive('suspender')
            ->andThrow(new \RuntimeException('banco fora'));
        $this->logarComum();

        $this->estourarConfirmacao();

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'banco fora');
    }

    public function test_falha_ao_despachar_o_estouro_nao_impede_o_logout(): void
    {
        Exceptions::fake();
        Event::listen(ConfirmacaoDeIdentidadeEstourada::class, function (): void {
            throw new \RuntimeException('ouvinte quebrado');
        });
        [, $comum] = $this->logarComum();

        $this->estourarConfirmacao();

        // O ouvinte do app rodou antes do quebrado: a suspensao vale.
        $this->assertTrue($comum->refresh()->estaSuspenso());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'ouvinte quebrado');
    }

    // ---------------------------------------------------------------- deduplicacao

    public function test_estouro_da_confirmacao_do_admin_avisa_mesmo_depois_do_aviso_de_automacao(): void
    {
        $admin = $this->logarAdmin()['usuario'];

        $this->disparar();
        $this->estourarConfirmacao();

        // Cada motivo tem a propria janela de uma hora: um nao silencia o outro.
        $this->assertCount(2, $this->avisos(TipoAviso::AutomacaoAlta, $admin->email));
    }

    public function test_requisicao_recusada_entra_no_log_no_maximo_uma_vez_por_minuto(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->andReturnSelf();
        $recusar = fn (int|string|null $usuario, ?string $sessao = null) => event(
            new RequisicaoRecusada(['volume_duro' => 100], new Contexto($usuario, $sessao, 'clientes.index')),
        );

        $recusar(1);
        $recusar(1);
        $recusar(1);
        $recusar(2);
        $recusar(null, str_repeat('a', 32));
        $recusar(null, str_repeat('a', 32));

        $this->travel(61)->seconds();
        $recusar(1);

        // Usuario 1 (duas janelas), usuario 2 e a sessao anonima: 4 linhas, nao 7.
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($mensagem, $contexto) => is_array($contexto) && ($contexto['evento'] ?? null) === 'seguranca.requisicao_recusada')
            ->times(4);
    }
}
