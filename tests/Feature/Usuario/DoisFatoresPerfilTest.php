<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Enums\OrigemDoBloqueio;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash, RateLimiter};
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Aba Seguranca do Meu Perfil (ADR-0022): configurar, confirmar, gerar codigos
 * e desativar o proprio 2FA.
 */
class DoisFatoresPerfilTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    public function test_aba_seguranca_oferece_configurar(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('perfil.index', ['aba' => 'seguranca']))
            ->assertOk()
            ->assertSee('Configurar verificação em duas etapas');
    }

    public function test_desativar_avisa_que_sem_2fa_nao_exporta_quando_a_rede_exige(): void
    {
        $contexto = $this->criarRede();
        $contexto['rede']->forceFill(['confirmacao_ligada' => true, 'confirmacao_metodo' => 'so_codigo'])->save();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->ativarDoisFatores($funcionario);

        $this->actingAs($funcionario)->get(route('perfil.index', ['aba' => 'seguranca']))
            ->assertOk()
            ->assertSee('Sem ela, você não consegue exportar extratos nem relatórios.')
            ->assertDontSee('mudar as configurações de segurança da rede');
    }

    public function test_desativar_nao_avisa_de_exportacao_quando_a_rede_nao_exige(): void
    {
        $contexto = $this->criarRede();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);
        $this->ativarDoisFatores($funcionario);

        $this->actingAs($funcionario)->get(route('perfil.index', ['aba' => 'seguranca']))
            ->assertOk()
            ->assertSee('O login volta a pedir só a senha.')
            ->assertDontSee('Sem ela, você não consegue exportar');
    }

    public function test_desativar_avisa_o_admin_que_perde_as_configuracoes_de_seguranca(): void
    {
        $contexto = $this->criarRede();
        $this->ativarDoisFatores($contexto['usuario']);

        $this->actingAs($contexto['usuario'])->get(route('perfil.index', ['aba' => 'seguranca']))
            ->assertOk()
            ->assertSee('Sem ela, você não consegue mudar as configurações de segurança da rede.');
    }

    public function test_iniciar_grava_segredo_pendente_e_mostra_o_qr(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];

        $this->post(route('perfil.dois-fatores.iniciar'))
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']));

        $usuario->refresh();
        $this->assertNotNull($usuario->two_factor_secret);
        $this->assertFalse($usuario->temDoisFatoresAtivo(), 'Sem confirmar, o 2FA ainda nao vale.');

        $this->get(route('perfil.index', ['aba' => 'seguranca']))
            ->assertOk()
            ->assertSee('data-qr-dois-fatores', false)
            ->assertSee('<svg', false);
    }

    public function test_confirmar_com_codigo_certo_ativa_e_mostra_os_codigos_uma_vez(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->post(route('perfil.dois-fatores.iniciar'));

        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario), 'senha_2fa' => 'password'])
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']))
            ->assertSessionHas('codigos_recuperacao', fn ($c) => count($c) === DoisFatoresService::QTD_CODIGOS_RECUPERACAO);

        $this->assertTrue($usuario->refresh()->temDoisFatoresAtivo());

        $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertSee('data-codigos-recuperacao', false);
        $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertDontSee('data-codigos-recuperacao', false);
    }

    public function test_confirmar_pede_senha_antes_do_codigo(): void
    {
        $this->criarRedeAutenticada();
        $this->post(route('perfil.dois-fatores.iniciar'));

        $html = $this->get(route('perfil.index', ['aba' => 'seguranca']))->assertOk()->getContent();

        $posSenha = strpos($html, 'name="senha_2fa"');
        $posCodigo = strpos($html, 'data-codigo-verificacao');
        $this->assertNotFalse($posSenha);
        $this->assertNotFalse($posCodigo);
        $this->assertLessThan($posCodigo, $posSenha, 'A senha vem antes do codigo.');
        $this->assertMatchesRegularExpression('/data-exige-campo="campo-senha-2fa"[^>]*>/', $html);
        $this->assertStringContainsString('id="campo-senha-2fa"', $html);
        $this->assertStringContainsString('data-codigo-enviar', $html);
    }

    public function test_confirmar_com_codigo_errado_nao_ativa(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->post(route('perfil.dois-fatores.iniciar'));
        $errado = $this->codigoAtual($usuario) === '000000' ? '111111' : '000000';

        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $errado, 'senha_2fa' => 'password'])->assertSessionHas('erro');

        $this->assertFalse($usuario->refresh()->temDoisFatoresAtivo());
    }

    public function test_confirmar_sem_iniciar_e_recusado(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];

        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => '123456', 'senha_2fa' => 'password'])->assertSessionHas('erro');

        $this->assertFalse($usuario->refresh()->temDoisFatoresAtivo());
    }

    public function test_segredo_e_codigos_ficam_criptografados_e_fora_da_serializacao(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $codigos = $this->ativarDoisFatores($usuario);

        $bruto = DB::table('usuarios')->where('id', $usuario->id)->first();
        $this->assertNotSame($usuario->refresh()->two_factor_secret, $bruto->two_factor_secret);
        $this->assertStringNotContainsString($codigos[0], (string) $bruto->two_factor_recovery_codes);

        $array = $usuario->toArray();
        $this->assertArrayNotHasKey('two_factor_secret', $array);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $array);
    }

    public function test_novos_codigos_pedem_o_codigo_do_app(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $antigos = $this->ativarDoisFatores($usuario);

        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => $this->codigoAtual($usuario)])
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']))
            ->assertSessionHas('codigos_recuperacao');

        $this->assertFalse(app(DoisFatoresService::class)->usarCodigoRecuperacao($usuario->refresh(), $antigos[0]));
    }

    public function test_novos_codigos_recusam_a_senha(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);
        $antes = $usuario->refresh()->two_factor_recovery_codes;

        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => 'password'])
            ->assertSessionHasErrorsIn('codigos', 'codigo_2fa');

        $this->assertSame($antes, $usuario->refresh()->two_factor_recovery_codes);
        $this->assertSame(4, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($usuario));
    }

    public function test_novos_codigos_nao_aceitam_codigo_de_recuperacao(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $codigos = $this->ativarDoisFatores($usuario);

        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => $codigos[0], 'origem' => 'recuperacao'])
            ->assertSessionHasErrorsIn('codigos', 'codigo_2fa');

        // O codigo de recuperacao nao foi gasto.
        $this->assertTrue(app(DoisFatoresService::class)->usarCodigoRecuperacao($usuario->refresh(), $codigos[0]));
    }

    public function test_desativar_exige_o_codigo(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => '000000'])->assertSessionHasErrorsIn('desativar', 'codigo_2fa');
        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => 'password'])->assertSessionHasErrorsIn('desativar', 'codigo_2fa');

        $this->assertTrue($usuario->refresh()->temDoisFatoresAtivo());
        $this->assertSame(3, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($usuario));
    }

    public function test_desativar_com_o_codigo_desliga(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => $this->codigoAtual($usuario)])
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']));

        $usuario->refresh();
        $this->assertFalse($usuario->temDoisFatoresAtivo());
        $this->assertNull($usuario->two_factor_secret);
    }

    public function test_desligar_aceita_codigo_de_recuperacao(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $codigos = $this->ativarDoisFatores($usuario);

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => $codigos[1], 'origem' => 'recuperacao'])
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']))
            ->assertSessionHas('sucesso');

        $this->assertFalse($usuario->refresh()->temDoisFatoresAtivo());
    }

    public function test_codigo_de_recuperacao_errado_no_desligar_aparece_no_campo_proprio(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => 'AAAA-BBBB', 'origem' => 'recuperacao'])
            ->assertSessionHasErrorsIn('desativar', 'codigo_recuperacao');

        $this->assertTrue($usuario->refresh()->temDoisFatoresAtivo());
        $this->assertSame(4, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($usuario));
    }

    public function test_desligar_com_a_rede_exigindo_continua_recusado(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();

        // Recusa antes de olhar o codigo: nem gasta o passo, nem conta erro.
        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => '000000'])->assertSessionHas('erro');

        $this->assertTrue($contexto['usuario']->refresh()->temDoisFatoresAtivo());
        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($contexto['usuario']));
    }

    public function test_codigo_ja_usado_nao_conta(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);
        $codigo = $this->codigoAtual($usuario);

        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => $codigo])->assertSessionHas('codigos_recuperacao');
        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => $codigo])
            ->assertSessionHasErrorsIn('codigos', ['codigo_2fa' => ConfiguracoesDeSeguranca::MSG_CODIGO_JA_USADO]);

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($usuario));
    }

    public function test_quinto_codigo_errado_encerra_a_sessao_e_bloqueia(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($usuario), 600);
        }

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => '000000'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('erro', app(BloqueioDeConta::class)->mensagem($usuario->refresh(), OrigemDoBloqueio::Confirmacao));

        $this->assertGuest();
        $this->assertTrue($usuario->refresh()->estaBloqueado());
        $this->assertTrue($usuario->temDoisFatoresAtivo());
    }

    // ---------------------------------------------------------------------
    // Review (ADR-0022): defeitos encontrados na revisao, cobertos antes da correcao.
    // ---------------------------------------------------------------------

    /** Texto do invalid-feedback dentro do form marcado com data-form-2fa="$acao". */
    private function erroNoForm(string $html, string $acao): ?string
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $no = (new \DOMXPath($dom))
            ->query("//form[@data-form-2fa='{$acao}']//*[contains(concat(' ', @class, ' '), ' invalid-feedback ') or contains(concat(' ', @class, ' '), ' codigo-aviso ')][normalize-space()]")
            ->item(0);

        return $no !== null ? trim($no->textContent) : null;
    }

    public function test_codigo_errado_no_desativar_aparece_no_form_de_desativar(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);

        $html = $this->followingRedirects()
            ->from(route('perfil.index', ['aba' => 'seguranca']))
            ->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => '000000'])
            ->assertOk()
            ->getContent();

        $this->assertSame(ConfiguracoesDeSeguranca::MSG_CODIGO_INVALIDO, $this->erroNoForm($html, 'desativar'));
        $this->assertNull($this->erroNoForm($html, 'codigos'), 'O erro do desativar nao pode aparecer no form de gerar codigos.');
    }

    public function test_codigo_errado_ao_gerar_codigos_aparece_no_form_de_codigos(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->ativarDoisFatores($usuario);

        $html = $this->followingRedirects()
            ->from(route('perfil.index', ['aba' => 'seguranca']))
            ->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => '000000'])
            ->assertOk()
            ->getContent();

        $this->assertSame(ConfiguracoesDeSeguranca::MSG_CODIGO_INVALIDO, $this->erroNoForm($html, 'codigos'));
        $this->assertNull($this->erroNoForm($html, 'desativar'));
    }

    /** tratarErro devolvia TODO o input com withInput(): a senha ia parar na sessao. */
    public function test_codigo_nao_fica_guardado_na_sessao_quando_a_acao_e_recusada(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->ativarDoisFatores($contexto['usuario']);
        $contexto['rede']->forceFill(['exigir_2fa' => true])->save();

        $this->delete(route('perfil.dois-fatores.desativar'), ['codigo_2fa' => $this->codigoAtual($contexto['usuario'])])
            ->assertSessionHas('erro')
            ->assertSessionMissing('_old_input.codigo_2fa');
    }

    /**
     * Sessao esquecida aberta nao pode amarrar a conta ao celular de outra pessoa:
     * ligar o 2FA pede a senha — na confirmacao, o momento em que ele passa a valer.
     */
    public function test_confirmar_exige_a_senha(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];
        $this->post(route('perfil.dois-fatores.iniciar'))->assertRedirect();

        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario)])
            ->assertSessionHasErrorsIn('confirmar', 'senha_2fa');
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario), 'senha_2fa' => 'errada'])
            ->assertSessionHasErrorsIn('confirmar', 'senha_2fa');

        $this->assertFalse($usuario->refresh()->temDoisFatoresAtivo());
    }

    /**
     * Sessoes abertas so com a senha (outro computador, celular perdido) nao podem
     * sobreviver a ativacao do 2FA: `auth.session` + logoutOtherDevices.
     */
    public function test_ativar_2fa_derruba_as_outras_sessoes_e_mantem_a_atual(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];

        // "Outro aparelho": uma sessao que guardou o hash da senha de antes da ativacao.
        $hashDeAntes = auth()->guard('web')->hashPasswordForCookie($usuario->password);

        $this->post(route('perfil.dois-fatores.iniciar'));
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario), 'senha_2fa' => 'password'])
            ->assertSessionHas('codigos_recuperacao');

        // A sessao atual continua valendo...
        $this->get(route('perfil.index'))->assertOk();
        $this->assertAuthenticatedAs($usuario);

        // ...e a do outro aparelho cai no proximo request.
        $this->flushSession();
        $this->actingAs($usuario->refresh())
            ->withSession(['password_hash_web' => $hashDeAntes, 'empresas_atuais' => [$usuario->empresa_id]])
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        // A senha continua a mesma para o dono.
        $this->assertTrue(Hash::check('password', $usuario->refresh()->password));
    }

    /**
     * O `throttle:N,1` numerico usa como chave so o usuario: configurar, confirmar
     * e gerar codigos dividiam o mesmo balde, e um erro de digitacao no caminho
     * normal de configuracao terminava em 429. Cada acao precisa do proprio limite.
     */
    public function test_configurar_com_um_erro_de_digitacao_nao_esbarra_no_limite(): void
    {
        $usuario = $this->criarRedeAutenticada()['usuario'];

        $this->post(route('perfil.dois-fatores.iniciar'))->assertRedirect();
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => '000001', 'senha_2fa' => 'password'])->assertRedirect();
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario), 'senha_2fa' => 'password'])->assertRedirect();
        $usuario->refresh()->forceFill(['two_factor_ultimo_passo' => null])->save();

        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => '000001'])->assertRedirect();
        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => '000002'])->assertRedirect();
        $this->post(route('perfil.dois-fatores.codigos'), ['codigo_2fa' => $this->codigoAtual($usuario)])
            ->assertRedirect(route('perfil.index', ['aba' => 'seguranca']))
            ->assertSessionHas('codigos_recuperacao');
    }
}
