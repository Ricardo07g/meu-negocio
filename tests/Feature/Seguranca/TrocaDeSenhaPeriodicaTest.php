<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, RateLimiter};
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * Item "Troca de senha periodica" em Seguranca > Configuracoes (spec 2026-12-21, 8.5): ligar,
 * desligar e mudar o periodo pedem o codigo do app, como os outros itens.
 */
class TrocaDeSenhaPeriodicaTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const CHAVE = 'troca_senha_periodica';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    /** @return array{rede: Rede, usuario: Usuario, outroAdmin: Usuario} */
    private function adminComDoisFatores(): array
    {
        $contexto = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], PerfilAcesso::ADMIN);
        $this->actingAs($contexto['usuario']);
        $this->ativarDoisFatores($contexto['usuario']);

        return ['rede' => $contexto['rede'], 'usuario' => $contexto['usuario'], 'outroAdmin' => $outroAdmin];
    }

    private function alterar(bool $ativa, string $codigo): TestResponse
    {
        return $this->patchJson(route('seguranca.configuracoes.alterar', self::CHAVE), ['ativa' => $ativa, 'codigo' => $codigo]);
    }

    private function mudarPeriodo(string $dias, string $codigo): TestResponse
    {
        return $this->patchJson(route('seguranca.configuracoes.modo', self::CHAVE), ['modo' => $dias, 'codigo' => $codigo]);
    }

    /** @return list<string> */
    private function avisados(): array
    {
        return Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::TrocaDeSenhaPeriodicaAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->values()->all();
    }

    public function test_admin_liga_com_o_codigo_e_grava_desde(): void
    {
        Mail::fake();
        ['rede' => $rede, 'usuario' => $admin, 'outroAdmin' => $outroAdmin] = $this->adminComDoisFatores();

        $this->alterar(true, $this->codigoAtual($admin))
            ->assertOk()
            ->assertSessionHas('sucesso', 'Troca de senha periódica ativada. Registrado na auditoria.');

        $rede->refresh();
        $this->assertTrue($rede->troca_senha_periodica);
        $this->assertSame(45, $rede->troca_senha_dias);
        $this->assertTrue($rede->troca_senha_desde?->equalTo(now()));

        $registro = Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirTrocaDeSenhaPeriodica->value)->sole();
        $this->assertSame($admin->id, (int) $registro->causer_id);
        $this->assertSame(45, $registro->properties['dias']);
        $this->assertSame([$outroAdmin->email], $this->avisados());
    }

    public function test_desligar_grava_trilha(): void
    {
        Mail::fake();
        ['rede' => $rede, 'usuario' => $admin, 'outroAdmin' => $outroAdmin] = $this->adminComDoisFatores();
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_desde' => now()->subDays(3)])->save();

        $this->alterar(false, $this->codigoAtual($admin))->assertOk();

        $this->assertFalse($rede->refresh()->troca_senha_periodica);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirTrocaDeSenhaPeriodica->value)->count());
        $this->assertSame([$outroAdmin->email], $this->avisados());
    }

    public function test_mudar_periodo_com_o_codigo(): void
    {
        Mail::fake();
        ['rede' => $rede, 'usuario' => $admin] = $this->adminComDoisFatores();
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_desde' => now()->subDays(10)])->save();

        $this->mudarPeriodo('30', $this->codigoAtual($admin))
            ->assertOk()
            ->assertSessionHas('sucesso', 'Troca de senha periódica: agora a senha vale por 30 dias. Registrado na auditoria.');

        $rede->refresh();
        $this->assertSame(30, $rede->troca_senha_dias);
        // Mudar o periodo da a todos o prazo inteiro a partir de agora.
        $this->assertTrue($rede->troca_senha_desde?->equalTo(now()));

        $registro = Activity::query()->where('description', DescricaoAtividade::PeriodoDaTrocaDeSenhaAlterado->value)->sole();
        $this->assertSame(45, $registro->properties['de']);
        $this->assertSame(30, $registro->properties['para']);
    }

    public function test_periodo_fora_da_lista_e_recusado(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->adminComDoisFatores();
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_desde' => now()])->save();

        $this->mudarPeriodo('15', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonPath('errors.configuracao.0', 'Escolha um dos períodos da lista.');

        $this->assertSame(45, $rede->refresh()->troca_senha_dias);
        $this->assertSame(0, RateLimiter::attempts(ConfirmacaoDeIdentidade::chaveDasTentativas($admin)));
    }

    public function test_periodo_vazio_pede_um_periodo_da_lista(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->adminComDoisFatores();
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_desde' => now()])->save();

        // A mensagem e a do item (antes falava "como o codigo e pedido", da exportacao).
        $this->mudarPeriodo('', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonPath('errors.modo.0', 'Escolha um dos períodos da lista.');
    }

    public function test_periodo_com_item_desligado_e_recusado(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->adminComDoisFatores();

        $this->mudarPeriodo('30', $this->codigoAtual($admin))
            ->assertUnprocessable()
            ->assertJsonPath('errors.configuracao.0', 'Ligue o item antes de escolher o período.');

        $this->assertSame(45, $rede->refresh()->troca_senha_dias);
    }

    public function test_nao_admin_recebe_403(): void
    {
        $contexto = $this->criarRede();
        $comum = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $this->actingAs($comum);
        $this->ativarDoisFatores($comum);

        $this->alterar(true, $this->codigoAtual($comum))->assertForbidden();
        $this->mudarPeriodo('30', $this->codigoAtual($comum))->assertForbidden();

        $this->assertFalse($contexto['rede']->refresh()->troca_senha_periodica);
    }

    public function test_mudanca_na_rede_a_nao_toca_a_rede_b(): void
    {
        $redeB = $this->criarRede('b')['rede'];
        ['usuario' => $admin] = $this->adminComDoisFatores();

        $this->alterar(true, $this->codigoAtual($admin))->assertOk();

        $redeB->refresh();
        $this->assertFalse($redeB->troca_senha_periodica);
        $this->assertNull($redeB->troca_senha_desde);
    }

    public function test_tela_mostra_o_item_e_os_periodos(): void
    {
        ['rede' => $rede, 'usuario' => $admin] = $this->adminComDoisFatores();

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertSee('Troca de senha periódica')
            ->assertSee('Pedir senha nova a cada')
            ->assertSee('Ligue o item para escolher o período.')
            ->assertSeeInOrder(['30 dias', '45 dias', '60 dias', '90 dias'])
            ->assertSee('data-chave="troca_senha_periodica"', false)
            ->assertSee('data-pergunta="Pedir senha nova a cada 30 dias?"', false);

        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_desde' => now()])->save();
        // O usuario logado guarda a rede da requisicao anterior: relido, ve o item ligado.
        $this->actingAs($admin->fresh());

        $this->get(route('seguranca.configuracoes'))->assertOk()
            ->assertDontSee('Ligue o item para escolher o período.')
            ->assertSee('value="45"', false);
    }
}
