<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Seguranca\Services\SuspensaoDeConta;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Suspensao de conta (GuardaBot parte 2, fase B): marca a conta, derruba a sessao
 * na proxima requisicao e recusa o login, sempre com mensagem generica.
 */
class SuspensaoTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const MENSAGEM = 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.';

    private function servico(): SuspensaoDeConta
    {
        return app(SuspensaoDeConta::class);
    }

    public function test_suspender_marca_a_conta_e_gira_o_remember_token(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $usuario->forceFill(['remember_token' => 'antigo'])->save();

        $this->assertTrue($this->servico()->suspender($usuario, 'automacao_suspeita'));

        $usuario->refresh();
        $this->assertTrue($usuario->estaSuspenso());
        $this->assertSame('automacao_suspeita', $usuario->motivo_suspensao);
        $this->assertNotSame('antigo', $usuario->remember_token);
        $this->assertSame(60, strlen((string) $usuario->remember_token));
    }

    public function test_suspender_de_novo_nao_faz_nada(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->servico()->suspender($usuario, 'primeiro');
        $quando = $usuario->refresh()->suspenso_em;
        $logs = Activity::count();

        $this->assertFalse($this->servico()->suspender($usuario->refresh(), 'segundo'));

        $usuario->refresh();
        $this->assertSame('primeiro', $usuario->motivo_suspensao);
        $this->assertEquals($quando, $usuario->suspenso_em);
        $this->assertSame($logs, Activity::count());
    }

    /**
     * Duas requisicoes que carregaram o usuario antes de qualquer uma suspender (dois eventos
     * altos ao mesmo tempo): so a primeira suspende — e so ela avisa os Admins.
     */
    public function test_suspensao_concorrente_so_vale_para_uma_chamada(): void
    {
        $id = $this->criarRede()['usuario']->id;
        $primeira = Usuario::withoutGlobalScopes()->findOrFail($id);
        $segunda = Usuario::withoutGlobalScopes()->findOrFail($id);

        $this->assertTrue($this->servico()->suspender($primeira, 'automacao'));
        $this->assertFalse($this->servico()->suspender($segunda, 'confirmacao_estourada'));

        $this->assertSame('automacao', Usuario::withoutGlobalScopes()->findOrFail($id)->motivo_suspensao);
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::ContaSuspensa->value)->count());
        // Quem chamou ve a conta como ficou no banco.
        $this->assertTrue($primeira->estaSuspenso());
        $this->assertSame('automacao', $primeira->motivo_suspensao);
    }

    public function test_suspensao_e_reativacao_entram_no_activity_log(): void
    {
        ['usuario' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->criarRede();
        $alvo = $this->criarUsuarioComum($rede, $empresa);

        $this->servico()->suspender($alvo, 'volume');
        $this->servico()->reativar($alvo->refresh(), $admin);

        $suspensao = Activity::where('description', DescricaoAtividade::ContaSuspensa->value)->firstOrFail();
        $this->assertSame($alvo->id, $suspensao->subject_id);
        $this->assertSame('volume', $suspensao->properties['motivo']);

        $reativacao = Activity::where('description', DescricaoAtividade::ContaReativada->value)->firstOrFail();
        $this->assertSame($alvo->id, $reativacao->subject_id);
        $this->assertSame($admin->id, $reativacao->causer_id);

        $alvo->refresh();
        $this->assertFalse($alvo->estaSuspenso());
        $this->assertNull($alvo->motivo_suspensao);
    }

    public function test_usuario_suspenso_cai_na_proxima_requisicao(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->actingAs($usuario)->get(route('dashboard'))->assertOk();

        $this->servico()->suspender($usuario, 'volume');

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => self::MENSAGEM]);
        $this->assertGuest();
    }

    public function test_requisicao_json_de_suspenso_recebe_401(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->servico()->suspender($usuario, 'volume');

        $this->actingAs($usuario->refresh())
            ->getJson(route('dashboard'))
            ->assertStatus(401)
            ->assertJson(['message' => self::MENSAGEM]);
        $this->assertGuest();
    }

    public function test_suspenso_na_verificacao_de_email_tambem_cai(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->servico()->suspender($usuario, 'volume');

        $this->actingAs($usuario->refresh())
            ->get(route('verificacao.aviso'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => self::MENSAGEM]);
        $this->assertGuest();
    }

    public function test_usuario_desativado_com_sessao_aberta_tambem_cai(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->actingAs($usuario)->get(route('dashboard'))->assertOk();

        $usuario->forceFill(['ativo' => false])->save();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Sua conta está desativada.']);
        $this->assertGuest();
    }

    public function test_login_de_suspenso_e_recusado_com_mensagem_generica(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->servico()->suspender($usuario, 'automacao_suspeita');

        $resposta = $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        $resposta->assertSessionHasErrors(['email' => self::MENSAGEM]);
        $this->assertStringNotContainsString('automacao_suspeita', self::MENSAGEM);
        $this->assertStringNotContainsString(
            'automacao_suspeita',
            implode(' ', session('errors')->get('email')),
        );
        $this->assertGuest();
    }

    public function test_suspenso_nao_completa_o_login_em_duas_etapas(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->ativarDoisFatores($usuario);
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));

        $this->servico()->suspender($usuario->refresh(), 'volume');

        $this->post(route('login.dois-fatores'), ['codigo' => $this->codigoAtual($usuario)]);

        $this->assertGuest();
    }

    public function test_sessoes_no_banco_do_suspenso_sao_apagadas(): void
    {
        config(['session.driver' => 'database']);
        ['usuario' => $alvo, 'rede' => $rede, 'empresa' => $empresa] = $this->criarRede();
        $outro = $this->criarUsuarioComum($rede, $empresa);

        foreach ([$alvo, $outro] as $i => $u) {
            DB::table('sessions')->insert([
                'id' => 'sessao-'.$i,
                'user_id' => $u->id,
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        $this->servico()->suspender($alvo, 'volume');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $alvo->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $outro->id)->count());
    }

    public function test_falha_na_trilha_nao_desfaz_a_suspensao(): void
    {
        $usuario = $this->criarRede()['usuario'];
        Atividade::creating(fn () => throw new \RuntimeException('trilha fora do ar'));

        $this->assertTrue($this->servico()->suspender($usuario, 'automacao'));

        $this->assertTrue(Usuario::withoutGlobalScopes()->findOrFail($usuario->id)->estaSuspenso());
    }

    public function test_falha_na_trilha_nao_desfaz_a_reativacao(): void
    {
        ['usuario' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->criarRede();
        $alvo = $this->criarUsuarioComum($rede, $empresa);
        $this->servico()->suspender($alvo, 'automacao');
        Atividade::creating(fn () => throw new \RuntimeException('trilha fora do ar'));

        $this->assertTrue($this->servico()->reativar($alvo->refresh(), $admin));

        $this->assertFalse(Usuario::withoutGlobalScopes()->findOrFail($alvo->id)->estaSuspenso());
    }
}
