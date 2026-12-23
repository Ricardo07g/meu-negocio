<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, QuandoTrocarSenha, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfirmacaoDeIdentidade, TrocaDeSenha};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Mail, RateLimiter};
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * A barreira `exigir.troca.senha` e a tela "Crie uma senha nova" (spec 2026-12-21, 8.3 e 8.4).
 */
class TelaDeTrocaDeSenhaTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const NOVA = 'novaSenha2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    /** @return array{rede: Rede, empresa: Empresa, usuario: Usuario, comum: Usuario} pedido "agora" ja valendo, logado como o funcionario */
    private function comPedidoDoAdmin(): array
    {
        $contexto = $this->criarRede();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $this->travel(1)->minutes();
        app(TrocaDeSenha::class)->pedir($contexto['rede'], QuandoTrocarSenha::Agora);
        $this->actingAs($comum);

        return [...$contexto, 'comum' => $comum];
    }

    /** @return array{rede: Rede, empresa: Empresa, usuario: Usuario, comum: Usuario} item ligado ha `$dias` dias, logado como o funcionario */
    private function comPeriodica(int $diasDesdeALigacao, int $periodo = 45): array
    {
        $contexto = $this->criarRede();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $comum->forceFill(['senha_alterada_em' => now()->subDays(300)])->save();
        $contexto['rede']->forceFill([
            'troca_senha_periodica' => true,
            'troca_senha_dias' => $periodo,
            'troca_senha_desde' => now()->subDays($diasDesdeALigacao),
        ])->save();
        $this->actingAs($comum);

        return [...$contexto, 'comum' => $comum];
    }

    /** @param array<string, string> $dados */
    private function salvar(array $dados = []): TestResponse
    {
        return $this->post(route('senha.trocar.salvar'), [
            'senha_atual' => 'password',
            'password' => self::NOVA,
            'password_confirmation' => self::NOVA,
            ...$dados,
        ]);
    }

    // ── Barreira ──────────────────────────────────────────────────────────

    public function test_pagina_redireciona_para_a_troca_e_guarda_o_destino(): void
    {
        $this->comPedidoDoAdmin();

        $this->get(route('dashboard'))->assertRedirect(route('senha.trocar'));

        $this->assertSame(route('dashboard'), session('url.intended'));
    }

    public function test_json_recebe_403(): void
    {
        $this->comPedidoDoAdmin();

        $this->getJson(route('dashboard'))
            ->assertForbidden()
            ->assertJsonPath('message', 'Sua senha precisa ser trocada. Crie uma senha nova para continuar.')
            ->assertJsonPath('troca_senha', true);

        $this->assertNull(session('url.intended'));
    }

    public function test_json_traz_o_endereco_da_troca_e_o_cabecalho(): void
    {
        $this->comPedidoDoAdmin();

        // As telas com AJAX (agenda, carteira, extrato...) leem o cabecalho e levam a pessoa a troca.
        $this->getJson(route('dashboard'))
            ->assertForbidden()
            ->assertHeader('X-Troca-Senha', '1')
            ->assertJsonPath('trocar_url', route('senha.trocar'));
    }

    public function test_sem_motivo_passa(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_rede_que_exige_2fa_nao_entra_em_laco(): void
    {
        ['rede' => $rede] = $this->comPedidoDoAdmin();
        $rede->forceFill(['exigir_2fa' => true])->save();
        $this->actingAs(auth()->user()->fresh());

        $this->get(route('dashboard'))->assertRedirect(route('senha.trocar'));
        $this->get(route('senha.trocar'))->assertOk()->assertSee('Crie uma senha nova');

        $this->salvar()->assertRedirect(route('dashboard'));

        // Trocada a senha, quem nao tem o 2FA segue para configura-lo, como sempre.
        $this->get(route('dashboard'))->assertRedirect(route('perfil.index', ['aba' => 'seguranca']));
    }

    public function test_confirmacao_exigida_por_risco_nao_entra_em_laco_com_a_troca(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        $this->comPedidoDoAdmin();
        $sessao = [ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true];

        // Primeiro a confirmacao (o `verificar.conta` roda antes), depois a troca: a tela abre.
        $this->withSession($sessao)->get(route('dashboard'))->assertRedirect(route('identidade.confirmar'));
        $this->withSession($sessao)->get(route('identidade.confirmar'))->assertOk();
    }

    public function test_logout_continua_livre(): void
    {
        $this->comPedidoDoAdmin();

        $this->post(route('logout'))->assertRedirect(route('home'));

        $this->assertGuest();
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_mostra_o_motivo_periodico(): void
    {
        $this->comPeriodica(46);

        $this->get(route('senha.trocar'))->assertOk()
            ->assertSee('Crie uma senha nova')
            ->assertSee('Sua senha tem mais de 45 dias. Na sua rede, cada pessoa cria uma senha nova a cada 45 dias.')
            ->assertSee('Senha atual')
            ->assertSee('Salvar senha nova')
            ->assertSee('Sair do sistema')
            ->assertDontSee('Voltar ao site');
    }

    public function test_mostra_o_motivo_do_pedido(): void
    {
        $this->comPedidoDoAdmin();

        $this->get(route('senha.trocar'))->assertOk()
            ->assertSee('O administrador da sua rede pediu que toda a equipe crie uma senha nova. É uma medida de segurança.')
            // Troca obrigatoria: a unica saida e "Sair do sistema".
            ->assertDontSee('Voltar ao sistema');
    }

    public function test_sem_motivo_nem_aviso_volta_ao_inicio(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $hash = $contexto['usuario']->password;

        $this->get(route('senha.trocar'))->assertRedirect(route('dashboard'));
        $this->salvar()->assertRedirect(route('dashboard'));

        $this->assertSame($hash, $contexto['usuario']->refresh()->password);
    }

    public function test_aviso_permite_trocar_antes(): void
    {
        $this->comPeriodica(40);

        $this->get(route('dashboard'))->assertOk();
        // Troca antecipada (pela faixa) e opcional: quem desistir volta por um botao, nao so saindo.
        $this->get(route('senha.trocar'))->assertOk()->assertSee('Sua senha vence em 5 dias.')
            ->assertSee('Voltar ao sistema')
            ->assertSee('href="'.route('dashboard').'"', false);

        $this->salvar()->assertRedirect(route('dashboard'));
        $this->assertTrue(Hash::check(self::NOVA, auth()->user()->fresh()->password));
    }

    public function test_tela_ensina_o_caminho_de_quem_nao_lembra_a_senha_atual(): void
    {
        $this->comPedidoDoAdmin();

        $this->get(route('senha.trocar'))->assertOk()
            ->assertSee('Não lembra a senha atual? Saia do sistema e use “Esqueci minha senha” na tela de entrada.');
    }

    // ── Salvar ────────────────────────────────────────────────────────────

    public function test_troca_grava_senha_trilha_com_motivo_e_email(): void
    {
        Mail::fake();
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $this->get(route('dashboard'))->assertRedirect(route('senha.trocar'));

        $this->salvar()
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('sucesso', 'Senha trocada. Use a senha nova a partir de agora, inclusive no celular e em outros computadores.');

        $comum->refresh();
        $this->assertTrue(Hash::check(self::NOVA, $comum->password));
        $linha = Activity::query()->where('description', DescricaoAtividade::AlterouAPropriaSenha->value)->sole();
        $this->assertSame($comum->id, (int) $linha->causer_id);
        $this->assertSame('pedido_do_admin', $linha->properties['motivo']);

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::SenhaAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->values()->all();
        $this->assertSame([$comum->email], $avisados);

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_senha_atual_errada_conta_tentativa(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $hash = $comum->password;

        $this->salvar(['senha_atual' => 'errada12345'])
            ->assertSessionHasErrors(['senha_atual' => 'A senha atual está incorreta.']);

        $this->assertSame($hash, $comum->refresh()->password);
        $this->assertSame(4, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($comum));
        $this->get(route('senha.trocar'))->assertSee('Restam 4 tentativas.');
    }

    public function test_quinto_erro_encerra_a_sessao_e_bloqueia(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($comum), 600);
        }

        $this->salvar(['senha_atual' => 'errada12345'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', app(BloqueioDeConta::class)->mensagem($comum->refresh(), OrigemDoBloqueio::TrocaDeSenha));

        $this->assertGuest();
        $this->assertTrue($comum->refresh()->estaBloqueado());
        $linha = Activity::query()->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)->sole();
        $this->assertSame(OrigemDoBloqueio::TrocaDeSenha->value, $linha->properties['origem']);
    }

    public function test_quinto_erro_de_quem_tem_2fa_fala_da_senha_e_nao_do_codigo(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $this->ativarDoisFatores($comum);
        $this->actingAs($comum->refresh());
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($comum), 600);
        }

        $resposta = $this->salvar(['senha_atual' => 'errada12345'])->assertRedirect(route('login'));

        // Nesta tela so se digita senha: falar de "codigo errado" confundiria quem foi bloqueado.
        $this->assertStringContainsString('várias tentativas com a senha errada', (string) $resposta->getSession()->get('erro'));
    }

    public function test_quinto_erro_com_area_logada_ativa_bloqueia_e_nao_suspende(): void
    {
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($comum), 600);
        }

        // Num pedido por incidente a equipe inteira digita a senha antiga ao mesmo tempo: esquecer
        // nao e sinal de robo. Bloqueia 10 min (passa sozinho) em vez de suspender (so o Admin desfaz).
        $this->salvar(['senha_atual' => 'errada12345'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', app(BloqueioDeConta::class)->mensagem($comum->refresh(), OrigemDoBloqueio::TrocaDeSenha));

        $this->assertTrue($comum->refresh()->estaBloqueado());
        $this->assertFalse($comum->estaSuspenso());
    }

    public function test_login_durante_o_bloqueio_da_troca_fala_da_senha_mesmo_com_2fa(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $this->ativarDoisFatores($comum);
        $this->actingAs($comum->refresh());
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($comum), 600);
        }
        $this->salvar(['senha_atual' => 'errada12345'])->assertRedirect(route('login'));

        // Dentro dos 10 minutos, com a senha certa: o login explica o bloqueio pela senha (o que
        // a pessoa errou), nao pelo codigo do app (o metodo dela).
        $this->post(route('login'), ['email' => $comum->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => app(BloqueioDeConta::class)->mensagem($comum->refresh(), OrigemDoBloqueio::TrocaDeSenha)]);
        $this->assertStringContainsString('a senha errada', app(BloqueioDeConta::class)->mensagem($comum));
    }

    public function test_log_do_estouro_traz_a_origem(): void
    {
        config(['logging.channels.seguranca' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('seguranca');
        $log = Log::channel('seguranca')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $log);
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($comum), 600);
        }

        $this->salvar(['senha_atual' => 'errada12345'])->assertRedirect(route('login'));

        // Um alerta que conte os estouros separa a troca de senha (esquecimento) dos demais.
        $estouros = array_values(array_filter($log->getRecords(), fn ($r) => ($r->context['evento'] ?? null) === 'seguranca.identidade_estourada'));
        $this->assertCount(1, $estouros);
        $this->assertSame(OrigemDoBloqueio::TrocaDeSenha->value, $estouros[0]->context['origem'] ?? null);
    }

    public function test_senha_fraca_e_recusada(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();

        $this->salvar(['password' => 'abc12345', 'password_confirmation' => 'abc12345'])->assertSessionHasErrors('password');

        $this->assertFalse(Hash::check('abc12345', $comum->refresh()->password));
        // Erro de formato nao chega a conferir a senha atual: nao conta tentativa.
        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($comum));
    }

    public function test_senha_atual_nao_volta_na_sessao_quando_a_nova_e_recusada(): void
    {
        $this->comPedidoDoAdmin();

        $this->salvar(['password' => 'abc12345', 'password_confirmation' => 'abc12345'])->assertSessionHasErrors('password');

        // A sessao fica no banco: a senha atual nao pode ir junto so para repreencher o campo.
        $this->assertNull(session()->getOldInput('senha_atual'));
    }

    public function test_confirmacao_diferente_e_recusada(): void
    {
        $this->comPedidoDoAdmin();

        $this->salvar(['password_confirmation' => 'outraSenha2026'])
            ->assertSessionHasErrors(['password' => 'A confirmação da senha nova não confere.']);
    }

    public function test_igual_a_atual_e_recusada(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $comum->forceFill(['password' => Hash::make('senhaForte2026')])->save();
        // A senha forte e de antes do pedido (o model marcaria agora): ela ainda precisa trocar.
        Usuario::withoutGlobalScopes()->whereKey($comum->id)->update(['senha_alterada_em' => now()->subDay()]);
        $this->actingAs($comum->fresh());

        $this->salvar(['senha_atual' => 'senhaForte2026', 'password' => 'senhaForte2026', 'password_confirmation' => 'senhaForte2026'])
            ->assertSessionHasErrors(['password' => 'A senha nova precisa ser diferente da atual.']);
    }

    public function test_senha_atual_nao_e_aparada(): void
    {
        ['comum' => $comum] = $this->comPedidoDoAdmin();
        $comum->forceFill(['password' => Hash::make('senhaForte2026 ')])->save();
        Usuario::withoutGlobalScopes()->whereKey($comum->id)->update(['senha_alterada_em' => now()->subDay()]);
        $this->actingAs($comum->fresh());

        // A senha vale como foi digitada, igual ao login: o espaco do fim faz parte dela.
        $this->salvar(['senha_atual' => 'senhaForte2026 '])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    }

    public function test_troca_de_senha_mostra_o_painel_e_as_saidas_no_fim(): void
    {
        $this->comPeriodica(46);

        $this->get(route('senha.trocar'))->assertOk()
            ->assertSee('Hora de criar uma senha nova')
            ->assertSee('class="mn-regras" id="regras-da-senha"', false)
            ->assertSeeInOrder(['Salvar senha nova', 'mn-entrada-ou', 'Sair do sistema'], false)
            ->assertDontSee('href="'.route('home').'"', false);
    }
}
