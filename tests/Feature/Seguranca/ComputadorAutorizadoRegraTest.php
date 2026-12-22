<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Exceptions\NegocioException;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * A regra do computador autorizado (spec 2026-12-22, 8.1 a 8.3): o cracha do navegador, a
 * autorizacao da pessoa, o prazo que vence na virada do dia e as recusas do service.
 */
class ComputadorAutorizadoRegraTest extends TestCase
{
    use RefreshDatabase;

    private ComputadorAutorizado $servico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'));
        $this->servico = app(ComputadorAutorizado::class);
    }

    /** @return array{rede: Rede, empresa: Empresa, admin: Usuario, comum: Usuario} */
    private function redeComItem(string $sufixo = 'a'): array
    {
        $contexto = $this->criarRede($sufixo);
        $contexto['rede']->forceFill(['computador_autorizado' => true])->save();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);

        return ['rede' => $contexto['rede'], 'empresa' => $contexto['empresa'], 'admin' => $contexto['usuario'], 'comum' => $comum];
    }

    private function navegador(?string $token = null, string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'): Request
    {
        $cookies = $token !== null ? [ComputadorAutorizado::COOKIE => $token] : [];

        return Request::create('/', 'GET', [], $cookies, [], ['HTTP_USER_AGENT' => $ua]);
    }

    public function test_vencimento_cai_na_virada_do_dia_em_sao_paulo(): void
    {
        $vence = $this->servico->vencimento(CarbonImmutable::parse('2026-12-22 15:00:00', 'UTC'), 3);

        $this->assertSame('2027-03-23 03:00:00', $vence->utc()->format('Y-m-d H:i:s'));
    }

    public function test_pedir_cria_o_cracha_e_grava_so_o_hash(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $this->actingAs($comum);
        $request = $this->navegador();

        $pedido = $this->servico->pedir($comum, $request, '  Recepção  ');

        $token = $this->servico->token($request);
        $this->assertNotNull($token);
        $this->assertSame(40, strlen($token));
        $this->assertTrue(Cookie::hasQueued(ComputadorAutorizado::COOKIE));
        $this->assertSame(hash('sha256', $token), $pedido->computador_hash);
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pedido->situacao);
        $this->assertSame('Recepção', $pedido->nome);
        $this->assertSame('Chrome no Windows', $pedido->navegador);
        $linha = json_encode(AutorizacaoDeComputador::query()->first()?->getAttributes());
        $this->assertStringNotContainsString($token, (string) $linha);
    }

    public function test_pedir_duas_vezes_mantem_uma_linha_viva(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $this->actingAs($comum);
        $request = $this->navegador(Str::random(40));

        $primeiro = $this->servico->pedir($comum, $request, null);
        $segundo = $this->servico->pedir($comum, $request, 'Caixa');

        $this->assertSame($primeiro->id, $segundo->id);
        $this->assertSame(1, AutorizacaoDeComputador::query()->vivas()->count());
        $this->assertSame('Caixa', $segundo->refresh()->nome);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::PediuAutorizacaoDeComputador->value)->count());
    }

    public function test_quarto_pedido_encerra_o_mais_antigo(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        $this->actingAs($comum);

        $pedidos = [];
        foreach (range(1, 4) as $i) {
            $this->travel(1)->minutes();
            $pedidos[] = $this->servico->pedir($comum, $this->navegador(Str::random(40)), "PC {$i}");
        }

        $this->assertSame(3, AutorizacaoDeComputador::query()->where('situacao', SituacaoDaAutorizacao::Pendente)->count());
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $pedidos[0]->refresh()->situacao);
        $this->assertSame(MotivoDoEncerramento::Substituida, $pedidos[0]->motivo_encerramento);
    }

    public function test_pedido_depois_de_vencida_encerra_a_vencida_e_abre_outro(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $token = Str::random(40);
        $vencida = AutorizacaoDeComputadorFactory::new()->aprovada($admin)->doToken($token)
            ->create(['usuario_id' => $comum->id, 'expira_em' => now()->subMinute()]);
        $this->actingAs($comum);

        $novo = $this->servico->pedir($comum, $this->navegador($token), null);

        $this->assertNotSame($vencida->id, $novo->id);
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $vencida->refresh()->situacao);
        $this->assertSame(MotivoDoEncerramento::Vencida, $vencida->motivo_encerramento);
        $this->assertSame(1, AutorizacaoDeComputador::query()->vivas()->count());
    }

    public function test_autorizacao_vale_so_para_a_pessoa_e_o_navegador(): void
    {
        ['comum' => $maria, 'admin' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $ana = $this->criarUsuarioComum($rede, $empresa);
        $token = Str::random(40);
        AutorizacaoDeComputadorFactory::new()->aprovada($admin)->doToken($token)->create(['usuario_id' => $maria->id]);
        $this->actingAs($maria);

        $this->assertNotNull($this->servico->autorizacaoValida($maria, $this->navegador($token)));
        $this->assertNull($this->servico->autorizacaoValida($maria, $this->navegador(Str::random(40))));
        $this->assertNull($this->servico->autorizacaoValida($maria, $this->navegador()));
        $this->actingAs($ana);
        $this->assertNull($this->servico->autorizacaoValida($ana, $this->navegador($token)));
    }

    public function test_aprovar_grava_forma_prazo_e_trilha(): void
    {
        ['comum' => $comum, 'admin' => $admin, 'rede' => $rede] = $this->redeComItem();
        $rede->forceFill(['computador_autorizado_meses' => 6])->save();
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comum->id, 'nome' => 'Recepção']);
        $this->actingAs($admin);

        $this->servico->aprovar($pedido, $admin);

        $pedido->refresh();
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $pedido->situacao);
        $this->assertSame(FormaDeAprovacao::Admin, $pedido->forma);
        $this->assertSame($admin->id, $pedido->decidida_por_id);
        $this->assertSame('2027-06-23 03:00:00', $pedido->expira_em?->utc()->format('Y-m-d H:i:s'));
        $registro = Activity::query()->where('description', DescricaoAtividade::AutorizouComputador->value)->sole();
        $this->assertSame($comum->id, $registro->subject_id);
        $this->assertSame($admin->id, $registro->causer_id);
        $this->assertSame('Recepção', $registro->properties['nome']);
    }

    public function test_aprovar_recusa_o_que_nao_esta_pendente(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $aprovada = AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $comum->id]);
        $this->actingAs($admin);

        $this->expectException(NegocioException::class);
        $this->servico->aprovar($aprovada, $admin);
    }

    public function test_aprovar_recusa_pedido_de_admin(): void
    {
        ['admin' => $admin, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $outroAdmin = $this->criarUsuarioComum($rede, $empresa, PerfilAcesso::ADMIN);
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $outroAdmin->id]);
        $this->actingAs($admin);

        $this->expectException(NegocioException::class);
        $this->servico->aprovar($pedido, $admin);
    }

    public function test_aprovar_recusa_outra_rede(): void
    {
        ['comum' => $comumA] = $this->redeComItem('a');
        ['admin' => $adminB] = $this->redeComItem('b');
        $pedidoA = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comumA->id]);
        $this->actingAs($adminB);

        $this->expectException(AuthorizationException::class);
        $this->servico->aprovar($pedidoA, $adminB);
    }

    public function test_comum_nao_aprova(): void
    {
        ['comum' => $comum, 'rede' => $rede, 'empresa' => $empresa] = $this->redeComItem();
        $colega = $this->criarUsuarioComum($rede, $empresa);
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $colega->id]);
        $this->actingAs($comum);

        $this->expectException(AuthorizationException::class);
        $this->servico->aprovar($pedido, $comum);
    }

    public function test_recusar_grava_quem_e_trilha(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comum->id]);
        $this->actingAs($admin);

        $this->servico->recusar($pedido, $admin);

        $this->assertSame(SituacaoDaAutorizacao::Recusada, $pedido->refresh()->situacao);
        $this->assertSame($admin->id, $pedido->decidida_por_id);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RecusouComputador->value)->count());
    }

    public function test_revogar_recusa_o_navegador_em_uso_do_proprio_admin(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $token = Str::random(40);
        $propria = AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($token)->create(['usuario_id' => $admin->id]);
        $this->actingAs($admin);

        try {
            $this->servico->revogar($propria, $admin, $this->navegador($token));
            $this->fail('Revogou o proprio navegador em uso.');
        } catch (NegocioException) {
            $this->assertSame(SituacaoDaAutorizacao::Aprovada, $propria->refresh()->situacao);
        }
    }

    public function test_revogar_encerra_e_grava_trilha(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $aprovada = AutorizacaoDeComputadorFactory::new()->aprovada($admin)->create(['usuario_id' => $comum->id]);
        $this->actingAs($admin);

        $this->servico->revogar($aprovada, $admin, $this->navegador(Str::random(40)));

        $aprovada->refresh();
        $this->assertSame(SituacaoDaAutorizacao::Encerrada, $aprovada->situacao);
        $this->assertSame(MotivoDoEncerramento::Revogada, $aprovada->motivo_encerramento);
        $this->assertSame($admin->id, $aprovada->encerrada_por_id);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RevogouComputador->value)->count());
    }

    public function test_revogar_recusa_o_que_nao_esta_aprovado(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $pendente = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comum->id]);
        $this->actingAs($admin);

        $this->expectException(NegocioException::class);
        $this->servico->revogar($pendente, $admin, $this->navegador(Str::random(40)));
    }

    public function test_autorizar_navegador_do_admin_aprova_na_hora(): void
    {
        ['admin' => $admin] = $this->redeComItem();
        $this->actingAs($admin);
        $request = $this->navegador();

        $autorizacao = $this->servico->autorizarNavegadorDoAdmin($admin, $request);

        $this->assertSame(FormaDeAprovacao::AoConfigurar, $autorizacao->forma);
        $this->assertTrue($autorizacao->estaValida());
        $this->assertNotNull($this->servico->autorizacaoValida($admin, $request));
        $this->assertTrue(Cookie::hasQueued(ComputadorAutorizado::COOKIE));
    }

    public function test_encerrar_por_prazo_encerra_as_validas_da_rede_e_so_dela(): void
    {
        ['comum' => $comumA, 'admin' => $adminA, 'rede' => $redeA] = $this->redeComItem('a');
        ['comum' => $comumB, 'admin' => $adminB] = $this->redeComItem('b');
        $a1 = AutorizacaoDeComputadorFactory::new()->aprovada($adminA)->create(['usuario_id' => $comumA->id]);
        $a2 = AutorizacaoDeComputadorFactory::new()->aprovada($adminA)->create(['usuario_id' => $adminA->id]);
        $pendenteA = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comumA->id]);
        $b1 = AutorizacaoDeComputadorFactory::new()->aprovada($adminB)->create(['usuario_id' => $comumB->id]);

        $canceladas = $this->servico->encerrarTodasPorPrazo($redeA);

        $this->assertSame(2, $canceladas);
        foreach ([$a1, $a2] as $a) {
            $this->assertSame(SituacaoDaAutorizacao::Encerrada, $a->refresh()->situacao);
            $this->assertSame(MotivoDoEncerramento::PrazoAlterado, $a->motivo_encerramento);
        }
        $this->assertSame(SituacaoDaAutorizacao::Pendente, $pendenteA->refresh()->situacao);
        $this->assertSame(SituacaoDaAutorizacao::Aprovada, $b1->refresh()->situacao);
    }

    public function test_exigido_so_com_o_item_ligado(): void
    {
        ['comum' => $comum, 'rede' => $rede] = $this->redeComItem();

        $this->assertTrue($this->servico->exigido($comum));

        $rede->forceFill(['computador_autorizado' => false])->save();
        $this->assertFalse($this->servico->exigido($comum->refresh()));
    }

    public function test_modo_desligado_no_ambiente_dispensa_a_exigencia(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        config(['seguranca.computador_autorizado.modo' => ' Desligado ']);

        $this->assertFalse($this->servico->exigido($comum));
    }

    public function test_modo_desconhecido_vale_ativo(): void
    {
        ['comum' => $comum] = $this->redeComItem();
        config(['seguranca.computador_autorizado.modo' => 'desligad']);

        $this->assertTrue($this->servico->exigido($comum));
    }

    public function test_cracha_malformado_vale_como_sem_cracha(): void
    {
        $this->assertNull($this->servico->token($this->navegador('curto')));
        $this->assertNull($this->servico->token($this->navegador(str_repeat('!', 40))));
    }

    public function test_trilha_nao_guarda_token_nem_hash(): void
    {
        ['comum' => $comum, 'admin' => $admin] = $this->redeComItem();
        $token = Str::random(40);
        $this->actingAs($comum);
        $pedido = $this->servico->pedir($comum, $this->navegador($token), 'Recepção');
        $this->actingAs($admin);
        $this->servico->aprovar($pedido, $admin);

        $trilha = Activity::query()->get()->map(fn (Activity $a) => json_encode($a->properties))->implode(' ');
        $this->assertStringNotContainsString($token, $trilha);
        $this->assertStringNotContainsString(hash('sha256', $token), $trilha);
    }
}
