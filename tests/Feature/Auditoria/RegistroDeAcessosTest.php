<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Log, Password, URL};
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Acessos na trilha de auditoria (log `acessos`): entradas, saidas e tentativas — sem segredos,
 * sem o e-mail digitado e sempre na rede certa.
 */
class RegistroDeAcessosTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private function acessos(string $descricao): Collection
    {
        return Atividade::withoutGlobalScopes()->where('log_name', 'acessos')->where('description', $descricao)->get();
    }

    private function umAcesso(string $descricao): Atividade
    {
        $linhas = $this->acessos($descricao);
        $this->assertCount(1, $linhas, "Esperava uma linha '{$descricao}'.");

        return $linhas->first();
    }

    private function comDoisFatores(Usuario $usuario): Google2FA
    {
        $service = app(DoisFatoresService::class);
        $google2fa = app(Google2FA::class);
        $service->iniciar($usuario);
        $service->confirmar($usuario->fresh(), $google2fa->getCurrentOtp($usuario->fresh()->two_factor_secret));
        DB::table('usuarios')->where('id', $usuario->id)->update(['two_factor_ultimo_passo' => null]);

        return $google2fa;
    }

    public function test_entrar_registra_entrou_com_a_rede_do_usuario(): void
    {
        $a = $this->criarRede('a');

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password'])->assertRedirect();

        $linha = $this->umAcesso('Entrou');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertSame('senha', $linha->properties['via']);
        $this->assertFalse($linha->properties['lembrar_me']);
        $this->assertNull($linha->empresa_id);
    }

    /**
     * Voltar pelo cookie do "manter conectado" (sessao expirada, navegador reaberto) tambem
     * dispara o evento de entrada, mas sem senha: a linha diz que foi pelo cookie.
     */
    public function test_voltar_pelo_manter_conectado_registra_a_entrada_pelo_cookie(): void
    {
        $a = $this->criarRede('a');
        $usuario = $a['usuario'];
        $usuario->forceFill(['remember_token' => Str::random(60)])->save();
        $cookie = Auth::guard('web')->getRecallerName();

        $this->withCookie($cookie, $usuario->id.'|'.$usuario->remember_token.'|'.$usuario->getAuthPassword())
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertAuthenticatedAs($usuario);
        $linha = $this->umAcesso('Entrou');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($usuario->id, $linha->causer_id);
        $this->assertSame('lembrar_me', $linha->properties['via']);
    }

    public function test_entrar_com_dois_fatores_registra_via_senha_mais_2fa(): void
    {
        $a = $this->criarRede('a');
        $google2fa = $this->comDoisFatores($a['usuario']);

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);
        $this->post('/login/dois-fatores', ['codigo' => $google2fa->getCurrentOtp($a['usuario']->fresh()->two_factor_secret)]);

        $this->assertAuthenticatedAs($a['usuario']);
        $this->assertSame('senha+2fa', $this->umAcesso('Entrou')->properties['via']);
    }

    public function test_senha_certa_com_2fa_pendente_nao_registra_entrada(): void
    {
        $a = $this->criarRede('a');
        $this->comDoisFatores($a['usuario']);

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);

        $this->assertCount(0, $this->acessos('Entrou'));
    }

    public function test_sair_registra_saiu(): void
    {
        $a = $this->criarRedeAutenticada();

        $this->post('/logout')->assertRedirect();

        $linha = $this->umAcesso('Saiu');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
    }

    public function test_senha_incorreta_registra_tentativa_sem_causer_e_sem_a_senha(): void
    {
        $a = $this->criarRede('a');

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'senha-digitada-errada-77']);

        $linha = $this->umAcesso('Tentativa de entrada com senha incorreta');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertNull($linha->causer_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertStringNotContainsString('senha-digitada-errada-77', json_encode($linha->getAttributes()));
    }

    public function test_conta_inativa_registra_tentativa(): void
    {
        $a = $this->criarRede('a');
        $a['usuario']->forceFill(['ativo' => false])->save();

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);

        $linha = $this->umAcesso('Tentativa de entrada em conta inativa');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertNull($linha->causer_id);
        $this->assertGuest();
    }

    public function test_email_inexistente_nao_entra_na_auditoria_e_vai_ao_canal_seguranca_sem_o_email(): void
    {
        $this->garantirSeedsBase();
        // O canal `seguranca` de verdade, com um handler de teste: outras chamadas de Log
        // durante a requisicao seguem o fluxo normal e nao quebram o teste.
        config(['logging.channels.seguranca' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('seguranca');
        $handler = Log::channel('seguranca')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);

        $this->post('/login', ['email' => 'fantasma@exemplo.com', 'password' => 'qualquer-senha-123']);

        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('log_name', 'acessos')->count());
        $this->assertTrue($handler->hasWarningRecords(), 'Esperava um aviso no canal seguranca.');
        $texto = json_encode(array_map(fn ($r) => [$r->message, $r->context], $handler->getRecords()));
        $this->assertStringNotContainsString('fantasma@exemplo.com', $texto);
        $this->assertStringNotContainsString('qualquer-senha-123', $texto);
        $this->assertStringContainsString(hash_hmac('sha256', 'fantasma@exemplo.com', (string) config('app.key')), $texto);
    }

    public function test_codigo_de_dois_fatores_errado_registra_tentativa_do_usuario_pendente(): void
    {
        $a = $this->criarRede('a');
        $this->comDoisFatores($a['usuario']);

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);
        $this->post('/login/dois-fatores', ['codigo' => '000000']);

        $linha = $this->umAcesso('Código de verificação incorreto');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertNull($linha->causer_id);
        $this->assertStringNotContainsString('000000', json_encode($linha->getAttributes()));
    }

    public function test_codigo_de_recuperacao_errado_registra_tentativa_do_usuario_pendente(): void
    {
        $a = $this->criarRede('a');
        $this->comDoisFatores($a['usuario']);

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);
        $this->post('/login/dois-fatores', ['codigo_recuperacao' => 'ERRADO-9999']);

        $linha = $this->umAcesso('Código de verificação incorreto');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertNull($linha->causer_id);
        $this->assertStringNotContainsString('ERRADO-9999', json_encode($linha->getAttributes()));
        $this->assertGuest();
    }

    public function test_redefinicao_pelo_suporte_registra_sem_causer_com_motivo_e_operador(): void
    {
        $a = $this->criarRede('a');
        $this->comDoisFatores($a['usuario']);

        app(DoisFatoresService::class)->redefinirPeloSuporte($a['usuario']->fresh(), 'Perdeu o aparelho', 'operador-suporte');

        $linha = $this->umAcesso('Verificação em duas etapas redefinida pelo suporte');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertNull($linha->causer_id);
        $this->assertSame('Perdeu o aparelho', $linha->properties['motivo']);
        $this->assertSame('operador-suporte', $linha->properties['operador']);
        $this->assertNull($a['usuario']->fresh()->two_factor_secret);
    }

    public function test_exigir_dois_fatores_na_rede_registra_quem_mudou_e_a_rede(): void
    {
        $a = $this->criarRedeAutenticada();
        $service = app(DoisFatoresService::class);

        $service->definirExigencia($a['rede'], true);
        $service->definirExigencia($a['rede']->fresh(), false);

        $exige = $this->umAcesso('Rede passou a exigir verificação em duas etapas');
        $this->assertSame($a['rede']->id, $exige->rede_id);
        $this->assertSame($a['usuario']->id, $exige->causer_id);
        $this->assertSame(Rede::class, $exige->subject_type);
        $deixou = $this->umAcesso('Rede deixou de exigir verificação em duas etapas');
        $this->assertSame($a['rede']->id, $deixou->rede_id);
    }

    public function test_exigencia_inalterada_nao_registra_nada(): void
    {
        $a = $this->criarRedeAutenticada();

        app(DoisFatoresService::class)->definirExigencia($a['rede']->fresh(), false);

        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', 'like', 'Rede % verificação em duas etapas')->count());
    }

    public function test_redefinir_senha_registra_redefiniu_a_senha(): void
    {
        $a = $this->criarRede('a');
        $token = Password::broker()->createToken($a['usuario']);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $a['usuario']->email,
            'password' => 'nova-senha-segura-9',
            'password_confirmation' => 'nova-senha-segura-9',
        ]);

        $linha = $this->umAcesso('Redefiniu a senha');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertStringNotContainsString('nova-senha-segura-9', json_encode($linha->getAttributes()));
    }

    public function test_confirmar_email_registra_confirmou_o_email(): void
    {
        $a = $this->criarRede('a');
        $a['usuario']->forceFill(['email_verified_at' => null])->save();
        $url = URL::temporarySignedRoute('verificacao.verificar', now()->addHour(), [
            'id' => $a['usuario']->id, 'hash' => sha1($a['usuario']->email),
        ]);

        $this->actingAs($a['usuario'])->get($url);

        $linha = $this->umAcesso('Confirmou o e-mail');
        $this->assertSame($a['rede']->id, $linha->rede_id);
    }

    public function test_registros_do_dois_fatores_vao_para_acessos_e_sem_empresa(): void
    {
        $a = $this->criarRede('a');
        $this->actingAs($a['usuario']);
        session(['empresas_atuais' => [$a['empresa']->id]]);
        $service = app(DoisFatoresService::class);
        $service->iniciar($a['usuario']);
        $service->confirmar($a['usuario']->fresh(), app(Google2FA::class)->getCurrentOtp($a['usuario']->fresh()->two_factor_secret));

        $linha = $this->umAcesso('Verificação em duas etapas ativada');
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertNull($linha->empresa_id);
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('log_name', 'default')->count());
    }

    public function test_login_nao_gera_linha_de_alteracoes_do_usuario(): void
    {
        $a = $this->criarRede('a');
        $antes = Atividade::withoutGlobalScopes()->where('log_name', 'alteracoes')->count();

        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);

        $this->assertSame($antes, Atividade::withoutGlobalScopes()->where('log_name', 'alteracoes')->count());
    }

    public function test_rede_alheia_nao_ve_os_acessos(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $this->post('/login', ['email' => $a['usuario']->email, 'password' => 'password']);
        $this->post('/logout');

        $this->actingAs($b['usuario']);

        $this->assertSame(0, Atividade::where('log_name', 'acessos')->count());
    }

    /** Tentativa sem login e sem causer: so as tres falhas de entrada podem ser gravadas assim. */
    public function test_tentativa_recusa_uma_descricao_que_nao_e_falha_de_entrada(): void
    {
        $a = $this->criarRede('a');

        try {
            RegistroDeAcessos::tentativa($a['usuario'], DescricaoAtividade::Entrou);
            $this->fail('Uma entrada bem-sucedida nao pode ser gravada como tentativa anonima.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, Atividade::withoutGlobalScopes()->where('log_name', 'acessos')->count());
        }
    }

    // ── Troca de senha (so o fato, nunca o valor) ──────────────────────────

    public function test_alterar_a_propria_senha_no_perfil_registra_o_fato_sem_a_senha(): void
    {
        $a = $this->criarRedeAutenticada();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'nova-senha-perfil-91',
            'password_confirmation' => 'nova-senha-perfil-91',
        ])->assertRedirect(route('perfil.index'));

        $linha = $this->umAcesso(DescricaoAtividade::AlterouAPropriaSenha->value);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($a['usuario']->id, $linha->subject_id);
        $this->assertSemSenha($linha, ['nova-senha-perfil-91', 'password']);
        $this->assertCount(0, $this->acessos(DescricaoAtividade::SenhaRedefinidaPorOutraPessoa->value));
    }

    public function test_redefinir_a_senha_de_outra_pessoa_registra_o_fato_sem_a_senha(): void
    {
        $a = $this->criarRedeAutenticada();
        $joana = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');

        $this->put(route('usuarios.update', $joana), [
            'nome' => $joana->nome,
            'email' => $joana->email,
            'password' => 'senha-dada-pelo-admin-55',
            'password_confirmation' => 'senha-dada-pelo-admin-55',
            'papel' => 'Recepcao',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect(route('usuarios.index'));

        $linha = $this->umAcesso(DescricaoAtividade::SenhaRedefinidaPorOutraPessoa->value);
        $this->assertSame($a['rede']->id, $linha->rede_id);
        $this->assertSame($a['usuario']->id, $linha->causer_id);
        $this->assertSame($joana->id, $linha->subject_id);
        $this->assertSemSenha($linha, ['senha-dada-pelo-admin-55']);
        $this->assertCount(0, $this->acessos(DescricaoAtividade::AlterouAPropriaSenha->value));
    }

    public function test_editar_o_proprio_cadastro_com_senha_nova_e_alterar_a_propria_senha(): void
    {
        $a = $this->criarRedeAutenticada();

        $this->put(route('usuarios.update', $a['usuario']), [
            'nome' => $a['usuario']->nome,
            'email' => $a['usuario']->email,
            'password' => 'minha-senha-nova-23',
            'password_confirmation' => 'minha-senha-nova-23',
            'papel' => 'Admin',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect(route('usuarios.index'));

        $this->assertSame($a['usuario']->id, $this->umAcesso(DescricaoAtividade::AlterouAPropriaSenha->value)->causer_id);
        $this->assertCount(0, $this->acessos(DescricaoAtividade::SenhaRedefinidaPorOutraPessoa->value));
    }

    public function test_editar_outra_pessoa_sem_senha_nova_nao_registra_troca_de_senha(): void
    {
        $a = $this->criarRedeAutenticada();
        $joana = $this->criarUsuarioComum($a['rede'], $a['empresa'], 'Recepcao');

        $this->put(route('usuarios.update', $joana), [
            'nome' => 'Joana Renomeada',
            'email' => $joana->email,
            'papel' => 'Recepcao',
            'empresas' => [$a['empresa']->id],
        ])->assertRedirect(route('usuarios.index'));

        $this->assertCount(0, $this->acessos(DescricaoAtividade::SenhaRedefinidaPorOutraPessoa->value));
        $this->assertCount(0, $this->acessos(DescricaoAtividade::AlterouAPropriaSenha->value));
    }

    /** @param list<string> $segredos */
    private function assertSemSenha(Atividade $linha, array $segredos): void
    {
        $gravado = json_encode($linha->getAttributes());
        $this->assertStringNotContainsString('password', (string) json_encode($linha->properties));

        foreach ($segredos as $segredo) {
            $this->assertStringNotContainsString($segredo, (string) $gravado);
        }
    }
}
