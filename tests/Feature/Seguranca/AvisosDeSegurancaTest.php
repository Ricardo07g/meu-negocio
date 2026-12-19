<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auth\Mail\{RecuperacaoSenhaMailable, VerificacaoEmailMailable};
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\{Log, Mail, RateLimiter, Route};
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** Avisos de seguranca por e-mail (GuardaBot parte 2, fase B). */
class AvisosDeSegurancaTest extends TestCase
{
    use RefreshDatabase;

    private function servico(): AvisosDeSeguranca
    {
        return app(AvisosDeSeguranca::class);
    }

    private function enviar(): void
    {
        app(DeferredCallbackCollection::class)->invoke();
    }

    private function admin(array $contexto, array $atributos = []): Usuario
    {
        $usuario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Admin');
        $usuario->forceFill($atributos)->save();

        return $usuario;
    }

    public function test_avisa_so_os_admins_ativos_da_mesma_rede(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $segundoAdmin = $this->admin($a);
        $suspenso = $this->admin($a, ['suspenso_em' => now()]);
        $inativo = $this->admin($a, ['ativo' => false]);
        $apagado = $this->admin($a);
        $apagado->delete();
        $comum = $this->criarUsuarioComum($a['rede'], $a['empresa']);

        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        $this->enviar();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($a['usuario']->email));
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($segundoAdmin->email));
        foreach ([$b['usuario'], $suspenso, $inativo, $apagado, $comum] as $fora) {
            Mail::assertNotSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($fora->email));
        }
    }

    public function test_exceto_usuario_nao_recebe(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');
        $outro = $this->admin($a);

        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioSuspenso, excetoUsuarioId: $a['usuario']->id);
        $this->enviar();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 1);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($outro->email));
    }

    public function test_envio_acontece_depois_da_resposta(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');

        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        Mail::assertNothingSent();

        $this->enviar();
        Mail::assertSent(AvisoDeSegurancaMailable::class, 1);
    }

    public function test_duas_requisicoes_no_mesmo_teste_nao_duplicam_o_aviso(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');
        $redeId = $a['rede']->id;
        Route::get('/_teste-aviso-seguranca', function () use ($redeId) {
            app(AvisosDeSeguranca::class)->avisarAdminsDaRede($redeId, TipoAviso::UsuarioCriado);

            return 'ok';
        });

        $this->get('/_teste-aviso-seguranca')->assertOk();
        Mail::assertSent(AvisoDeSegurancaMailable::class, 1);

        $this->get('/_teste-aviso-seguranca')->assertOk();
        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
    }

    public function test_teto_envia_um_resumo_e_retem_o_resto(): void
    {
        Mail::fake();
        config(['seguranca.avisos.teto' => 2]);
        $a = $this->criarRede('a');
        $quantos = 5;

        for ($i = 0; $i < $quantos; $i++) {
            $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        }
        $this->enviar();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 3);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->tipo === TipoAviso::UsuarioCriado);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->tipo === TipoAviso::Resumo && isset($m->detalhes['retido_ate']));
    }

    public function test_teto_e_por_rede(): void
    {
        Mail::fake();
        config(['seguranca.avisos.teto' => 1]);
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        $this->servico()->avisarAdminsDaRede($b['rede']->id, TipoAviso::UsuarioCriado);
        $this->enviar();

        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($b['usuario']->email) && $m->tipo === TipoAviso::UsuarioCriado);
        $this->assertTrue(RateLimiter::tooManyAttempts('avisos-seguranca:rede:'.$a['rede']->id, 1));
    }

    public function test_falha_no_envio_nao_derruba_e_registra(): void
    {
        $a = $this->criarRede('a');
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('conexão descartada'));
        $registrado = null;
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('error')->once()->andReturnUsing(function (string $mensagem, array $contexto) use (&$registrado): void {
            $registrado = $contexto;
        });

        // Sem excecao aqui: a falha do envio fica no log.
        $this->servico()->avisarAdminsDaRede($a['rede']->id, TipoAviso::UsuarioCriado);
        $this->enviar();

        $this->assertSame([
            'evento' => 'seguranca.aviso_falhou',
            'tipo' => 'usuario_criado',
            'rede_id' => $a['rede']->id,
            'excecao' => TransportException::class,
        ], $registrado);
    }

    public function test_aviso_ao_usuario_vai_tambem_para_o_email_extra(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');

        $this->servico()->avisarUsuario($a['usuario'], TipoAviso::EmailAlterado, emailExtra: 'antigo@example.com');
        $this->enviar();

        Mail::assertSent(AvisoDeSegurancaMailable::class, 2);
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo('antigo@example.com'));
        Mail::assertSent(AvisoDeSegurancaMailable::class, fn ($m) => $m->hasTo($a['usuario']->email));
    }

    public function test_conteudo_e_generico_e_tem_link(): void
    {
        $a = $this->criarRede('a');
        $mailable = new AvisoDeSegurancaMailable(TipoAviso::AutomacaoAlta, [
            'usuario' => 'Maria',
            'quando' => '19/12/2026 10:00',
            'link' => route('dashboard'),
        ]);

        $html = $mailable->render();

        $this->assertStringContainsString('Detectamos uma atividade incomum', $html);
        $this->assertStringContainsString('Maria', $html);
        $this->assertStringContainsString('19/12/2026 10:00', $html);
        $this->assertStringContainsString(route('dashboard'), $html);
        $this->assertStringNotContainsStringIgnoringCase('automação', $html);
        $this->assertStringNotContainsStringIgnoringCase('robô', $html);
        // Sem pixel de rastreio: a unica imagem e o logo da marca, servido pelo proprio sistema.
        preg_match_all('/<img[^>]*src="([^"]*)"/i', $html, $imagens);
        foreach ($imagens[1] as $src) {
            $this->assertStringContainsString('/assets/images/marca-mn.png', $src);
        }
        $this->assertSame('Atividade incomum detectada — Meu Negócio', $mailable->envelope()->subject);
    }

    /**
     * O nome e do proprio usuario (editavel, qualquer caractere) e vai num e-mail oficial para
     * todos os Admins: escapar o HTML nao basta, o Markdown tambem nao pode virar link, imagem
     * ou titulo.
     */
    public function test_nome_do_usuario_e_escapado_no_email(): void
    {
        $this->criarRede('a');
        $mailable = new AvisoDeSegurancaMailable(TipoAviso::UsuarioSuspenso, [
            'usuario' => 'Maria [Reative a conta aqui](https://exemplo-malicioso.test/link) '
                ."![](https://exemplo-malicioso.test/pixel.png) <https://exemplo-malicioso.test/auto>\n\n# Titulo falso",
            'quando' => '19/12/2026 10:00',
            'link' => route('dashboard'),
        ]);

        $html = $mailable->render();

        $this->assertStringContainsString('Maria', $html);
        $this->assertStringContainsString('Reative a conta aqui', $html);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*href="https:\/\/exemplo-malicioso\.test/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<img[^>]*src="https:\/\/exemplo-malicioso\.test/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<h1[^>]*>\s*Titulo falso/i', $html);
    }

    /** O escape do Markdown vale para todo e-mail do sistema: os links dos e-mails da conta seguem inteiros. */
    public function test_emails_de_senha_e_de_confirmacao_seguem_com_o_link(): void
    {
        $urlVerificacao = url('/email/verificar/1/hash?expires=1&signature=abc');
        $urlRedefinicao = route('senha.redefinir.form', ['token' => 'tok', 'email' => 'pessoa@example.com']);

        $verificacao = (new VerificacaoEmailMailable($urlVerificacao, 'Ana [x](https://exemplo-malicioso.test/y)'))->render();
        $recuperacao = (new RecuperacaoSenhaMailable('tok', 'pessoa@example.com'))->render();

        foreach ([[$verificacao, $urlVerificacao], [$recuperacao, $urlRedefinicao]] as [$html, $url]) {
            $this->assertStringContainsString('href="'.$url.'"', html_entity_decode($html));
            $this->assertDoesNotMatchRegularExpression('/<a[^>]*href="https:\/\/exemplo-malicioso\.test/i', $html);
        }
        $this->assertStringContainsString('Ana', $verificacao);
    }
}
