<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MotivoTrocaDeSenha, OrigemDoBloqueio, TipoAviso};
use App\Modules\Seguranca\Enums\QuandoTrocarSenha;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\{BloqueioDeConta, ConfiguracoesDeSeguranca, ConfirmacaoDeIdentidade, TrocaDeSenha};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Mail, RateLimiter};
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * "Pedir troca de senha a toda a equipe" (spec 2026-12-21, 8.5): so o Admin da rede, com o codigo
 * do app; as mesmas recusas e o mesmo contador da mudanca de um item.
 */
class PedidoDeTrocaDeSenhaTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const MSG_JA_USADO = 'Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos).';

    protected function setUp(): void
    {
        parent::setUp();
        // 12:00 UTC = 09:00 em Sao Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    /** @return array{rede: Rede, empresa: Empresa, usuario: Usuario, comum: Usuario, outroAdmin: Usuario} */
    private function equipe(): array
    {
        $contexto = $this->criarRede('a');
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $comum->forceFill(['nome' => 'Bruno Lima'])->save();
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $outroAdmin->forceFill(['nome' => 'Carla Mendes'])->save();
        $this->actingAs($contexto['usuario']);
        $this->ativarDoisFatores($contexto['usuario']);
        $this->travel(1)->minutes();

        return [...$contexto, 'comum' => $comum, 'outroAdmin' => $outroAdmin];
    }

    private function pedir(string $quando, string $codigo): TestResponse
    {
        return $this->postJson(route('seguranca.configuracoes.troca-senha'), ['quando' => $quando, 'codigo' => $codigo]);
    }

    private function codigoErrado(Usuario $usuario): string
    {
        $google2fa = app(Google2FA::class);
        $segredo = (string) $usuario->refresh()->two_factor_secret;
        $passo = $google2fa->getTimestamp();
        $validos = array_map(fn (int $d): string => $google2fa->oathTotp($segredo, $passo + $d), range(-2, 2));

        foreach (['000000', '111111', '222222', '333333', '444444'] as $candidato) {
            if (! in_array($candidato, $validos, true)) {
                return $candidato;
            }
        }

        $this->fail('Nenhum candidato a codigo errado.');
    }

    private function assertSemPedido(Rede $rede): void
    {
        $rede->refresh();
        $this->assertNull($rede->troca_senha_pedida_em);
        $this->assertNull($rede->troca_senha_vale_a_partir);
        $this->assertSame(0, Activity::query()->where('description', DescricaoAtividade::PediuTrocaDeSenhaDaEquipe->value)->count());
    }

    public function test_pedir_agora_barra_a_equipe_no_proximo_acesso(): void
    {
        ['rede' => $rede, 'usuario' => $admin, 'comum' => $comum] = $this->equipe();

        $this->pedir('agora', $this->codigoAtual($admin))
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Troca de senha pedida para 3 pessoas. Registrado na auditoria.'])
            ->assertSessionHas('sucesso', 'Troca de senha pedida para 3 pessoas. Registrado na auditoria.');

        $rede->refresh();
        $this->assertTrue($rede->troca_senha_pedida_em?->equalTo(now()));
        $this->assertTrue($rede->troca_senha_vale_a_partir?->equalTo(now()));
        $this->assertSame(MotivoTrocaDeSenha::PedidoDoAdmin, app(TrocaDeSenha::class)->motivo($comum->refresh()));
    }

    public function test_pedir_amanha_grava_meia_noite_de_sao_paulo(): void
    {
        ['rede' => $rede, 'usuario' => $admin, 'comum' => $comum] = $this->equipe();

        $this->pedir('amanha', $this->codigoAtual($admin))
            ->assertOk()
            ->assertExactJson(['mensagem' => 'Troca de senha agendada para 22/12, a partir da meia-noite. Registrado na auditoria.']);

        $this->assertSame('2026-12-22 03:00:00', $rede->refresh()->troca_senha_vale_a_partir?->utc()->format('Y-m-d H:i:s'));
        $this->assertNull(app(TrocaDeSenha::class)->motivo($comum->refresh()));
    }

    public function test_trilha_e_aviso_aos_outros_admins(): void
    {
        Mail::fake();
        ['usuario' => $admin, 'outroAdmin' => $outroAdmin] = $this->equipe();

        $this->pedir('amanha', $this->codigoAtual($admin))->assertOk();

        $registro = Activity::query()->where('description', DescricaoAtividade::PediuTrocaDeSenhaDaEquipe->value)->sole();
        $this->assertSame($admin->id, (int) $registro->causer_id);
        $this->assertSame('amanha', $registro->properties['quando']);
        $this->assertSame('2026-12-22T03:00:00+00:00', $registro->properties['vale_a_partir']);

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::TrocaDeSenhaPedida)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->values()->all();
        $this->assertSame([$outroAdmin->email], $avisados);
    }

    public function test_sem_dois_fatores_e_recusado_sem_contar(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->pedir('agora', '123456')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['configuracao' => ConfiguracoesDeSeguranca::MSG_SEM_DOIS_FATORES]);

        $this->assertSemPedido($contexto['rede']);
        $this->assertSame(0, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($contexto['usuario'])));
    }

    public function test_codigo_invalido_conta_e_diz_quanto_resta(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->equipe();

        $this->pedir('agora', $this->codigoErrado($admin))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => ConfiguracoesDeSeguranca::MSG_CODIGO_INVALIDO])
            ->assertJsonPath('restantes', 4);

        $this->assertSemPedido($rede);
    }

    public function test_codigo_ja_usado_nao_conta(): void
    {
        ['usuario' => $admin] = $this->equipe();
        $codigo = $this->codigoAtual($admin);

        $this->pedir('amanha', $codigo)->assertOk();
        $this->pedir('amanha', $codigo)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => self::MSG_JA_USADO])
            ->assertJsonPath('restantes', null);

        $this->assertSame(5, app(ConfirmacaoDeIdentidade::class)->tentativasRestantes($admin));
    }

    public function test_quinto_erro_encerra_a_sessao(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->equipe();
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit(ConfirmacaoDeIdentidade::chaveDasTentativas($admin), 600);
        }

        $this->pedir('agora', $this->codigoErrado($admin))
            ->assertUnauthorized()
            ->assertJsonPath('encerrada', true)
            ->assertJsonPath('message', app(BloqueioDeConta::class)->mensagem($admin->refresh()));

        $this->assertGuest();
        $this->assertTrue($admin->refresh()->estaBloqueado());
        $linha = Activity::query()->where('description', DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo->value)->sole();
        $this->assertSame(OrigemDoBloqueio::Configuracoes->value, $linha->properties['origem']);
        $this->assertSemPedido($rede);
    }

    public function test_quando_invalido_e_recusado(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->equipe();

        $this->pedir('ontem', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quando' => 'Escolha quando a troca começa: agora ou amanhã.']);

        $this->assertSemPedido($rede);
    }

    public function test_nao_admin_recebe_403(): void
    {
        ['rede' => $rede, 'comum' => $comum] = $this->equipe();
        $this->actingAs($comum);
        $this->ativarDoisFatores($comum);

        $this->pedir('agora', $this->codigoAtual($comum))->assertForbidden();

        $this->assertSemPedido($rede);
    }

    public function test_admin_que_pede_agora_ve_a_confirmacao_na_tela_de_troca(): void
    {
        ['usuario' => $admin] = $this->equipe();

        $this->pedir('agora', $this->codigoAtual($admin))->assertOk();

        // A janela recarrega as Configuracoes; a barreira leva o proprio Admin a troca, e a
        // confirmacao do pedido vai junto (senao ele nunca sabe que deu certo).
        $this->get(route('seguranca.configuracoes'))->assertRedirect(route('senha.trocar'));
        $this->get(route('senha.trocar'))->assertOk()
            ->assertSee('Troca de senha pedida para 3 pessoas. Registrado na auditoria.');
    }

    /** @return array<string, array{0: string}> */
    public static function acoesDoService(): array
    {
        return ['ligar item' => ['alterar'], 'mudar modo' => ['alterarModo'], 'pedir troca' => ['pedirTrocaDeSenha']];
    }

    #[DataProvider('acoesDoService')]
    public function test_service_recusa_quem_nao_pode_configurar(string $acao): void
    {
        ['rede' => $rede, 'comum' => $comum] = $this->equipe();
        $this->ativarDoisFatores($comum);
        $servico = app(ConfiguracoesDeSeguranca::class);
        $codigo = $this->codigoAtual($comum);

        // Defesa em profundidade: um comando ou job que chame o service direto, sem o FormRequest.
        $this->expectException(AuthorizationException::class);

        try {
            match ($acao) {
                'alterar' => $servico->alterar($comum, 'troca_senha_periodica', true, $codigo),
                'alterarModo' => $servico->alterarModo($comum, 'dois_fatores_exportar', 'cada_download', $codigo),
                'pedirTrocaDeSenha' => $servico->pedirTrocaDeSenha($comum, QuandoTrocarSenha::Agora, $codigo),
            };
        } finally {
            $rede->refresh();
            $this->assertFalse($rede->troca_senha_periodica);
            $this->assertNull($rede->troca_senha_pedida_em);
        }
    }

    public function test_pedido_da_rede_a_nao_barra_a_rede_b(): void
    {
        $b = $this->criarRede('b');
        ['usuario' => $admin] = $this->equipe();

        $this->pedir('agora', $this->codigoAtual($admin))->assertOk();

        $this->assertNull($b['rede']->refresh()->troca_senha_pedida_em);
        $this->assertNull(app(TrocaDeSenha::class)->motivo($b['usuario']->refresh()));
    }

    public function test_admin_da_rede_b_nao_ve_o_pedido_nem_os_nomes_da_rede_a(): void
    {
        $b = $this->criarRede('b');
        ['rede' => $rede] = $this->equipe();
        app(TrocaDeSenha::class)->pedir($rede, QuandoTrocarSenha::Amanha);
        $this->actingAs($b['usuario']->fresh());

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertDontSee('Troca agendada')
            ->assertDontSee('Bruno Lima')
            ->assertDontSee('Carla Mendes')
            ->assertSee('data-total="1"', false); // so o Admin da rede B
    }

    public function test_rede_no_payload_e_ignorada(): void
    {
        $b = $this->criarRede('b');
        ['rede' => $rede, 'usuario' => $admin] = $this->equipe();

        $this->postJson(route('seguranca.configuracoes.troca-senha'), [
            'quando' => 'agora',
            'codigo' => $this->codigoAtual($admin),
            'rede_id' => $b['rede']->getKey(),
        ])->assertOk();

        $this->assertNotNull($rede->refresh()->troca_senha_pedida_em);
        $this->assertNull($b['rede']->refresh()->troca_senha_pedida_em);
    }

    public function test_tela_mostra_o_pedido_agendado_e_quem_falta(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->equipe();
        app(TrocaDeSenha::class)->pedir($rede, QuandoTrocarSenha::Amanha);
        $this->actingAs($admin->fresh());

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Pedir troca de senha a toda a equipe')
            ->assertSee('Troca agendada para 22/12, a partir da meia-noite.')
            ->assertSee('0 de 3 pessoas já trocaram a senha.')
            ->assertSee('Ainda faltam: '.$admin->nome.', Bruno Lima e Carla Mendes.')
            ->assertSee('Pedir de novo');
    }

    public function test_tela_mostra_o_pedido_vigente_e_o_progresso(): void
    {
        ['rede' => $rede, 'usuario' => $admin, 'comum' => $comum] = $this->equipe();
        app(TrocaDeSenha::class)->pedir($rede, QuandoTrocarSenha::Agora);
        $this->travel(1)->minutes();
        // O proprio Admin ja trocou (senao a barreira o levaria a tela de troca).
        $admin->forceFill(['password' => Hash::make('novaSenha2026')])->save();
        $this->actingAs($admin->fresh());

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Troca pedida em 21/12 às 09:01.')
            ->assertSee('1 de 3 pessoas já trocaram a senha.')
            ->assertSee('Ainda faltam: Bruno Lima e Carla Mendes.');

        $comum->forceFill(['password' => Hash::make('novaSenha2026')])->save();
        Usuario::withoutGlobalScopes()->whereKey($this->outroAdminId($rede))->update(['senha_alterada_em' => now()]);

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('3 de 3 pessoas já trocaram a senha.')
            ->assertSee('Todos já trocaram a senha.');
    }

    public function test_botao_desabilitado_sem_dois_fatores_e_ganchos_do_js(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('data-pedir-troca-senha', false)
            ->assertSee('data-url="'.route('seguranca.configuracoes.troca-senha').'"', false)
            ->assertSee('data-total="1"', false);

        $this->assertMatchesRegularExpression('/<button[^>]*data-pedir-troca-senha[^>]*\sdisabled\b/s', (string) $resposta->getContent());
    }

    public function test_datas_do_pedido_ficam_fora_da_trilha_de_alteracoes(): void
    {
        ['usuario' => $admin] = $this->equipe();

        $this->pedir('agora', $this->codigoAtual($admin))->assertOk();

        $comAsDatas = Activity::query()->where('log_name', 'alteracoes')->get()->filter(
            fn (Activity $a): bool => str_contains((string) json_encode($a->properties), 'troca_senha_pedida_em'),
        );
        $this->assertCount(0, $comAsDatas);
    }

    private function outroAdminId(Rede $rede): int
    {
        return (int) Usuario::withoutGlobalScopes()->where('rede_id', $rede->id)->where('nome', 'Carla Mendes')->value('id');
    }
}
