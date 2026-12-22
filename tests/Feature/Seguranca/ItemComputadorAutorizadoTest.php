<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Configuracoes\{CatalogoDeSeguranca, ItemDeSeguranca};
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, MotivoDoEncerramento, SituacaoDaAutorizacao, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\{ComputadorAutorizado, ConfirmacaoDeIdentidade};
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, RateLimiter};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Item "Acesso so por computador autorizado" em Seguranca > Configuracoes (spec 2026-12-22, 8.7):
 * opcional (fora da nota), com o prazo como modo. Mudar o prazo cancela todas as autorizacoes
 * valendo — e o navegador de quem mudou continua autorizado.
 */
class ItemComputadorAutorizadoTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const CHAVE = 'computador_autorizado';

    private string $tokenDoAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->tokenDoAdmin = Str::random(40);
    }

    /** @return array{rede: Rede, empresa: Empresa, admin: Usuario, outroAdmin: Usuario} */
    private function adminComDoisFatores(bool $ligado = false): array
    {
        $contexto = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $this->actingAs($contexto['usuario']);
        $this->ativarDoisFatores($contexto['usuario']);

        if ($ligado) {
            $contexto['rede']->forceFill(['computador_autorizado' => true, 'computador_autorizado_meses' => 3])->save();
            AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->tokenDoAdmin)->create(['usuario_id' => $contexto['usuario']->id]);
            $this->actingAs($contexto['usuario']->fresh());
        }

        return ['rede' => $contexto['rede'], 'empresa' => $contexto['empresa'], 'admin' => $contexto['usuario'], 'outroAdmin' => $outroAdmin];
    }

    private function comCracha(): static
    {
        return $this->withCredentials()->withCookie(ComputadorAutorizado::COOKIE, $this->tokenDoAdmin);
    }

    private function alterar(bool $ativa, string $codigo): TestResponse
    {
        return $this->comCracha()->patchJson(route('seguranca.configuracoes.alterar', self::CHAVE), ['ativa' => $ativa, 'codigo' => $codigo]);
    }

    private function mudarPrazo(string $meses, string $codigo): TestResponse
    {
        return $this->comCracha()->patchJson(route('seguranca.configuracoes.modo', self::CHAVE), ['modo' => $meses, 'codigo' => $codigo]);
    }

    /** @return list<string> */
    private function avisados(): array
    {
        return Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ComputadorAutorizadoAlterado)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->values()->all();
    }

    // ── Ligar e desligar ──────────────────────────────────────────────────

    public function test_ligar_com_o_codigo_autoriza_o_navegador_de_quem_ligou(): void
    {
        Mail::fake();
        ['rede' => $rede, 'admin' => $admin, 'outroAdmin' => $outroAdmin] = $this->adminComDoisFatores();

        $resposta = $this->withCredentials()->patchJson(route('seguranca.configuracoes.alterar', self::CHAVE), ['ativa' => true, 'codigo' => $this->codigoAtual($admin)])
            ->assertOk()
            ->assertSessionHas('sucesso', 'Acesso só por computador autorizado ligado. Este computador ficou autorizado para você. Registrado na auditoria.')
            ->assertCookie(ComputadorAutorizado::COOKIE);

        $this->assertTrue($rede->refresh()->computador_autorizado);
        $token = (string) $resposta->getCookie(ComputadorAutorizado::COOKIE)?->getValue();
        $propria = AutorizacaoDeComputador::query()->where('usuario_id', $admin->id)->sole();
        $this->assertSame(hash('sha256', $token), $propria->computador_hash);
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $propria->situacao);
        $this->assertSame(FormaDeAprovacao::AoConfigurar, $propria->forma);
        $this->assertSame('2027-03-23 03:00:00', $propria->expira_em?->utc()->format('Y-m-d H:i:s'));

        $registro = Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirComputadorAutorizado->value)->sole();
        $this->assertSame($admin->id, (int) $registro->causer_id);
        $this->assertSame(3, $registro->properties['meses']);
        $this->assertSame([$outroAdmin->email], $this->avisados());

        // O navegador de quem ligou continua entrando.
        $this->actingAs($admin->fresh());
        $this->withCookie(ComputadorAutorizado::COOKIE, $token)->get(route('seguranca.configuracoes'))->assertOk();
    }

    public function test_desligar_encerra_os_pedidos_que_esperavam(): void
    {
        Mail::fake();
        ['admin' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->adminComDoisFatores(ligado: true);
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $this->criarUsuarioComum($rede, $empresa)->id]);
        $aprovada = AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $this->criarUsuarioComum($rede, $empresa)->id]);

        $this->alterar(false, $this->codigoAtual($admin))->assertOk();
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $aprovada->refresh()->situacao);

        // Religar dias depois nao ressuscita um pedido velho sem aviso: quem for barrado pede de novo
        // (e os Admins recebem o e-mail do pedido novo).
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $pedido->refresh()->situacao);
        $this->assertSame(MotivoDoEncerramento::ItemDesligado, $pedido->motivo_encerramento);
    }

    public function test_ligar_nao_gera_a_linha_automatica_de_alteracao_da_rede(): void
    {
        ['admin' => $admin] = $this->adminComDoisFatores();

        $this->withCredentials()->patchJson(route('seguranca.configuracoes.alterar', self::CHAVE), ['ativa' => true, 'codigo' => $this->codigoAtual($admin)])->assertOk();

        // Cada acao do item tem linha propria; a alteracao crua da rede seria uma segunda linha.
        $this->assertSame(0, Activity::query()->where('subject_type', (new Rede)->getMorphClass())->where('description', 'updated')->count());
    }

    public function test_desligar_mantem_as_autorizacoes(): void
    {
        Mail::fake();
        ['admin' => $admin, 'rede' => $rede, 'empresa' => $empresa, 'outroAdmin' => $outroAdmin] = $this->adminComDoisFatores(ligado: true);
        AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $this->criarUsuarioComum($rede, $empresa)->id]);

        $this->alterar(false, $this->codigoAtual($admin))
            ->assertOk()
            ->assertSessionHas('sucesso', 'Acesso só por computador autorizado desligado: a equipe volta a entrar de qualquer computador. Registrado na auditoria.');

        $this->assertFalse($rede->refresh()->computador_autorizado);
        $this->assertSame(2, AutorizacaoDeComputador::query()->where('situacao', SituacaoDaAutorizacao::Aprovada->value)->count());
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado->value)->count());
        $this->assertSame([$outroAdmin->email], $this->avisados());
    }

    // ── Prazo ─────────────────────────────────────────────────────────────

    public function test_mudar_o_prazo_cancela_todas_e_reautoriza_quem_mudou(): void
    {
        Mail::fake();
        ['admin' => $admin, 'rede' => $rede, 'empresa' => $empresa, 'outroAdmin' => $outroAdmin] = $this->adminComDoisFatores(ligado: true);
        $ana = $this->criarUsuarioComum($rede, $empresa);
        $beto = $this->criarUsuarioComum($rede, $empresa);
        $daAna = AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $ana->id]);
        AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $beto->id]);
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $beto->id]);
        auth()->logout();
        $redeB = $this->criarRede('b');
        $daRedeB = AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $redeB['usuario']->id]);
        $this->actingAs($admin->fresh());

        $this->mudarPrazo('6', $this->codigoAtual($admin))
            ->assertOk()
            ->assertSessionHas('sucesso', 'Acesso só por computador autorizado: agora cada aprovação vale por 6 meses. As autorizações anteriores foram canceladas. Registrado na auditoria.');

        $this->assertSame(6, $rede->refresh()->computador_autorizado_meses);
        $daAna->refresh();
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $daAna->situacao);
        $this->assertSame(MotivoDoEncerramento::PrazoAlterado, $daAna->motivo_encerramento);
        $this->assertSame(3, AutorizacaoDeComputador::query()->where('motivo_encerramento', MotivoDoEncerramento::PrazoAlterado->value)->count());
        // O pedido esperando nao e uma autorizacao: continua esperando.
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->refresh()->situacao);

        $nova = AutorizacaoDeComputador::query()->where('usuario_id', $admin->id)->where('situacao', SituacaoDaAutorizacao::Aprovada->value)->sole();
        $this->assertSame(hash('sha256', $this->tokenDoAdmin), $nova->computador_hash);
        $this->assertSame('2027-06-23 03:00:00', $nova->expira_em?->utc()->format('Y-m-d H:i:s'));

        $registro = Activity::query()->where('description', DescricaoAtividade::PrazoDoComputadorAutorizadoAlterado->value)->sole();
        $this->assertSame(3, $registro->properties['de']);
        $this->assertSame(6, $registro->properties['para']);
        $this->assertSame(3, $registro->properties['canceladas']);
        $this->assertSame([$outroAdmin->email], $this->avisados());

        $this->assertSame(SituacaoDaAutorizacao::Aprovada, AutorizacaoDeComputador::withoutGlobalScopes()->findOrFail($daRedeB->id)->situacao);
        $this->comCracha()->get(route('seguranca.configuracoes'))->assertOk();
    }

    public function test_prazo_fora_da_lista_e_recusado_sem_contar_erro(): void
    {
        ['admin' => $admin, 'rede' => $rede] = $this->adminComDoisFatores(ligado: true);

        $this->mudarPrazo('2', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonPath('errors.configuracao.0', 'Escolha um dos prazos da lista.');

        $this->assertSame(3, $rede->refresh()->computador_autorizado_meses);
        $this->assertSame(0, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($admin)));
    }

    public function test_prazo_com_item_desligado_e_recusado(): void
    {
        ['admin' => $admin, 'rede' => $rede] = $this->adminComDoisFatores();

        $this->mudarPrazo('6', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonPath('errors.configuracao.0', 'Ligue o item antes de escolher o prazo.');

        $this->assertSame(3, $rede->refresh()->computador_autorizado_meses);
    }

    public function test_codigo_errado_conta_e_nao_cancela_nada(): void
    {
        ['admin' => $admin, 'rede' => $rede] = $this->adminComDoisFatores(ligado: true);

        $this->mudarPrazo('6', '000000')->assertUnprocessable()->assertJsonPath('restantes', 4);

        $this->assertSame(3, $rede->refresh()->computador_autorizado_meses);
        $this->assertSame(1, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($admin)));
        $this->assertSame(0, AutorizacaoDeComputador::query()->where('situacao', SituacaoDaAutorizacao::Encerrada->value)->count());
    }

    public function test_codigo_ja_usado_e_recusado_sem_contar(): void
    {
        ['admin' => $admin, 'rede' => $rede] = $this->adminComDoisFatores(ligado: true);
        $codigo = $this->codigoAtual($admin);
        $this->mudarPrazo('6', $codigo)->assertOk();

        $this->mudarPrazo('12', $codigo)->assertUnprocessable()->assertJsonPath('restantes', null);

        $this->assertSame(6, $rede->refresh()->computador_autorizado_meses);
        $this->assertSame(0, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($admin)));
    }

    public function test_comum_recebe_403(): void
    {
        $contexto = $this->criarRede();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $this->actingAs($comum);
        $this->ativarDoisFatores($comum);

        $this->alterar(true, $this->codigoAtual($comum))->assertForbidden();

        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($this->tokenDoAdmin)->create(['usuario_id' => $comum->id]);
        $this->actingAs($comum->fresh());
        $this->mudarPrazo('6', $this->codigoAtual($comum))->assertForbidden();

        $this->assertSame(3, $contexto['rede']->refresh()->computador_autorizado_meses);
        $this->assertSame(1, AutorizacaoDeComputador::query()->count());
    }

    // ── Fora da nota ──────────────────────────────────────────────────────

    public function test_item_opcional_nao_muda_a_nota_nem_entra_no_que_falta(): void
    {
        $rede = $this->criarRede()['rede'];
        $catalogo = $this->app->make(CatalogoDeSeguranca::class);
        $antes = $catalogo->nota($rede);

        $this->assertNotContains(self::CHAVE, array_map(fn (ItemDeSeguranca $i): string => $i->chave(), $catalogo->faltam($rede)));

        $rede->forceFill(['computador_autorizado' => true])->save();
        $this->assertSame($antes, $catalogo->nota($rede));
        $this->assertSame(0, $catalogo->item(self::CHAVE)?->peso());
    }

    // ── Tela ──────────────────────────────────────────────────────────────

    public function test_tela_mostra_o_item_opcional_e_o_aviso_do_prazo(): void
    {
        ['rede' => $rede, 'empresa' => $empresa] = $this->adminComDoisFatores(ligado: true);
        AutorizacaoDeComputadorFactory::new()->aprovada()->create(['usuario_id' => $this->criarUsuarioComum($rede, $empresa)->id]);

        $this->comCracha()->get(route('seguranca.configuracoes'))
            ->assertOk()
            ->assertSee('Acesso só por computador autorizado')
            ->assertSee('Opcional: não muda a nota')
            ->assertSee('A autorização vale por')
            ->assertSeeInOrder(['1 mês', '3 meses', '6 meses', '1 ano'])
            ->assertSee('Mudar o prazo cancela todas as autorizações.')
            ->assertSeeText('Hoje são 2 autorizações valendo.')
            ->assertSee('data-alerta="As 2 autorizações de hoje serão canceladas agora.', false)
            ->assertSee('data-botao="Mudar e cancelar autorizações"', false)
            ->assertSee('data-pergunta="Autorização valer por 6 meses?"', false);
    }

    public function test_tela_com_item_desligado_nao_mostra_o_aviso_do_prazo(): void
    {
        $this->adminComDoisFatores();

        $this->get(route('seguranca.configuracoes'))
            ->assertOk()
            ->assertSee('Opcional: não muda a nota')
            ->assertSee('Ligue o item para escolher o prazo.')
            ->assertDontSee('Mudar o prazo cancela todas as autorizações.');
    }
}
