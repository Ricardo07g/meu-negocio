<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Password};
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Cada gatilho do fluxo existente avisa quem deve e so quem deve: Admins ativos da
 * mesma rede (menos o ator) ou o proprio usuario. Nunca a outra rede.
 */
class AvisosNosFluxosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    // ── Apoio ─────────────────────────────────────────────────────────────

    /**
     * A (ator, Admin) + A2 (outro Admin da mesma rede) + B (Admin da outra rede), todos criados
     * antes de logar (perfis sao por rede — #42).
     *
     * @return array{a: array{rede: Rede, empresa: Empresa, usuario: Usuario}, a2: Usuario, b: array{rede: Rede, empresa: Empresa, usuario: Usuario}}
     */
    private function cenario(): array
    {
        $b = $this->criarRede('b');
        $a = $this->criarRede('a');
        $a2 = $this->criarUsuarioComum($a['rede'], $a['empresa'], PerfilAcesso::ADMIN);

        $this->actingAs($a['usuario']);

        return ['a' => $a, 'a2' => $a2, 'b' => $b];
    }

    /** @return list<string> */
    private function destinatarios(TipoAviso $tipo): array
    {
        return Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === $tipo)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))
            ->sort()->values()->all();
    }

    private function assertAvisados(TipoAviso $tipo, array $esperados): void
    {
        sort($esperados);
        $this->assertSame($esperados, $this->destinatarios($tipo));
    }

    private function ativarDoisFatores(Usuario $usuario): void
    {
        $usuario->forceFill([
            'two_factor_secret' => 'ABCDEFGHIJKLMNOP',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => [],
        ])->save();
    }

    // ── Usuario criado / permissao alterada ───────────────────────────────

    public function test_usuario_criado_avisa_os_admins_da_rede_menos_o_criador(): void
    {
        $c = $this->cenario();
        $this->garantirRole('Profissional', $c['a']['rede']);

        $this->post(route('usuarios.store'), [
            'nome' => 'Nova Pessoa',
            'email' => 'nova@example.com',
            'password' => 'senha-forte-123',
            'papel' => 'Profissional',
            'empresas' => [$c['a']['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('usuarios', ['email' => 'nova@example.com']);
        $this->assertAvisados(TipoAviso::UsuarioCriado, [$c['a2']->email]);
    }

    public function test_registro_de_conta_nova_nao_avisa_ninguem(): void
    {
        $this->criarRede('a');

        $this->post(route('registrar'), [
            'nome' => 'Dona Nova',
            'email' => 'dona@example.com',
            'empresa' => 'Negocio Novo',
            'password' => 'senha-forte-123',
            'password_confirmation' => 'senha-forte-123',
        ]);

        $this->assertDatabaseHas('usuarios', ['email' => 'dona@example.com']);
        Mail::assertNotSent(AvisoDeSegurancaMailable::class);
    }

    public function test_troca_de_perfil_do_usuario_avisa_admins_menos_o_ator(): void
    {
        $c = $this->cenario();
        $this->garantirRole('Recepcao', $c['a']['rede']);
        $alvo = $this->criarUsuarioComum($c['a']['rede'], $c['a']['empresa']);

        $this->put(route('usuarios.update', $alvo), [
            'nome' => $alvo->nome,
            'email' => $alvo->email,
            'papel' => 'Recepcao',
            'empresas' => [$c['a']['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::PermissaoAlterada, [$c['a2']->email]);
    }

    public function test_editar_usuario_sem_trocar_o_perfil_nao_avisa_permissao(): void
    {
        $c = $this->cenario();
        $alvo = $this->criarUsuarioComum($c['a']['rede'], $c['a']['empresa']);

        $this->put(route('usuarios.update', $alvo), [
            'nome' => 'Outro Nome',
            'email' => $alvo->email,
            'papel' => 'Profissional',
            'empresas' => [$c['a']['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::PermissaoAlterada, []);
    }

    public function test_permissoes_do_perfil_alteradas_avisam_admins_da_rede_do_perfil(): void
    {
        $c = $this->cenario();
        $perfil = $this->garantirRole('Recepcao', $c['a']['rede']);
        $perfil->syncPermissions(['produto.ver']);

        $this->put(route('perfis-acesso.update', $perfil->id), [
            'name' => 'Recepcao',
            'permissoes' => ['produto.ver', 'cliente.ver'],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::PermissaoAlterada, [$c['a2']->email]);
    }

    public function test_perfil_salvo_sem_mudar_permissoes_nao_avisa(): void
    {
        $c = $this->cenario();
        $perfil = $this->garantirRole('Recepcao', $c['a']['rede']);
        $perfil->syncPermissions(['produto.ver']);

        $this->put(route('perfis-acesso.update', $perfil->id), [
            'name' => 'Recepcao Renomeada',
            'permissoes' => ['produto.ver'],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::PermissaoAlterada, []);
    }

    // ── 2FA ───────────────────────────────────────────────────────────────

    public function test_exigir_2fa_na_rede_avisa_admins_menos_o_ator(): void
    {
        $c = $this->cenario();
        $this->ativarDoisFatores($c['a']['usuario']);

        $this->patchJson(route('seguranca.configuracoes.alterar', 'dois_fatores_obrigatorio'), [
            'ativa' => true,
            'codigo' => app(Google2FA::class)->getCurrentOtp('ABCDEFGHIJKLMNOP'),
        ])->assertOk();

        $this->assertAvisados(TipoAviso::ExigenciaDoisFatoresAlterada, [$c['a2']->email]);
    }

    public function test_exigencia_inalterada_nao_avisa(): void
    {
        $c = $this->cenario();
        $this->ativarDoisFatores($c['a']['usuario']);

        $this->patchJson(route('seguranca.configuracoes.alterar', 'dois_fatores_obrigatorio'), [
            'ativa' => false,
            'codigo' => app(Google2FA::class)->getCurrentOtp('ABCDEFGHIJKLMNOP'),
        ])->assertOk();

        $this->assertAvisados(TipoAviso::ExigenciaDoisFatoresAlterada, []);
    }

    public function test_desativar_2fa_avisa_o_proprio_usuario(): void
    {
        $c = $this->cenario();
        $this->ativarDoisFatores($c['a']['usuario']);

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => app(Google2FA::class)->getCurrentOtp('ABCDEFGHIJKLMNOP')])
            ->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::DoisFatoresDesligado, [$c['a']['usuario']->email]);
    }

    public function test_admin_redefinir_2fa_de_usuario_avisa_o_usuario(): void
    {
        $c = $this->cenario();
        $alvo = $this->criarUsuarioComum($c['a']['rede'], $c['a']['empresa']);
        $this->ativarDoisFatores($alvo);

        $this->post(route('usuarios.redefinir-2fa', $alvo))->assertSessionHas('sucesso');

        $this->assertAvisados(TipoAviso::DoisFatoresDesligado, [$alvo->email]);
    }

    // ── E-mail e senha ────────────────────────────────────────────────────

    public function test_trocar_o_email_avisa_o_novo_e_o_antigo(): void
    {
        $c = $this->cenario();
        $antigo = $c['a']['usuario']->email;

        $this->post(route('perfil.atualizar'), ['nome' => 'Admin A', 'email' => 'novo@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::EmailAlterado, [$antigo, 'novo@example.com']);
    }

    public function test_salvar_perfil_sem_trocar_o_email_nao_avisa(): void
    {
        $c = $this->cenario();

        $this->post(route('perfil.atualizar'), ['nome' => 'Outro Nome', 'email' => $c['a']['usuario']->email])
            ->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::EmailAlterado, []);
    }

    public function test_trocar_a_senha_no_perfil_avisa_o_proprio_usuario(): void
    {
        $c = $this->cenario();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::SenhaAlterada, [$c['a']['usuario']->email]);
    }

    public function test_redefinir_a_senha_pelo_link_avisa_o_usuario(): void
    {
        $c = $this->cenario();
        auth()->logout();
        $usuario = $c['a']['usuario'];
        $token = Password::broker()->createToken($usuario);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $usuario->email,
            'password' => 'senha-nova-98765',
            'password_confirmation' => 'senha-nova-98765',
        ])->assertRedirect(route('login'));

        $this->assertAvisados(TipoAviso::SenhaAlterada, [$usuario->email]);
    }

    public function test_admin_definindo_senha_de_outro_usuario_avisa_o_usuario_afetado(): void
    {
        $c = $this->cenario();
        $alvo = $this->criarUsuarioComum($c['a']['rede'], $c['a']['empresa']);

        $this->put(route('usuarios.update', $alvo), [
            'nome' => $alvo->nome,
            'email' => $alvo->email,
            'password' => 'senha-nova-98765',
            'papel' => 'Profissional',
            'empresas' => [$c['a']['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::SenhaAlterada, [$alvo->email]);
    }

    public function test_admin_trocando_email_de_outro_usuario_avisa_o_novo_e_o_antigo(): void
    {
        $c = $this->cenario();
        $alvo = $this->criarUsuarioComum($c['a']['rede'], $c['a']['empresa']);
        $antigo = $alvo->email;

        $this->put(route('usuarios.update', $alvo), [
            'nome' => $alvo->nome,
            'email' => 'trocado@example.com',
            'papel' => 'Profissional',
            'empresas' => [$c['a']['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertAvisados(TipoAviso::EmailAlterado, [$antigo, 'trocado@example.com']);
    }
}
