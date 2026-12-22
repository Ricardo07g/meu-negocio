<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Enums\{MotivoTrocaDeSenha, QuandoTrocarSenha};
use App\Modules\Seguranca\Services\TrocaDeSenha;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A regra da troca de senha (spec 8.2): quando a pessoa precisa trocar (periodica ou pedido do
 * Admin), quando a faixa avisa e o progresso do pedido.
 */
class TrocaDeSenhaRegraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    private function regra(): TrocaDeSenha
    {
        return $this->app->make(TrocaDeSenha::class);
    }

    private function ligarPeriodica(Rede $rede, int $dias): void
    {
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_dias' => $dias, 'troca_senha_desde' => now()])->save();
    }

    private function trocarSenha(Usuario $usuario): void
    {
        $usuario->forceFill(['password' => Hash::make('outraSenha'.random_int(1000, 9999))])->save();
    }

    private function motivo(Usuario $usuario): ?MotivoTrocaDeSenha
    {
        return $this->regra()->motivo($usuario->refresh());
    }

    public function test_sem_item_e_sem_pedido_ninguem_troca(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $this->travel(400)->days();

        $this->assertNull($this->motivo($usuario));
        $this->assertNull($this->regra()->venceEm($usuario));
        $this->assertNull($this->regra()->aviso($usuario));
        $this->assertFalse($this->regra()->podeTrocar($usuario));
    }

    public function test_ligar_da_o_prazo_inteiro_a_quem_tem_senha_antiga(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $usuario->forceFill(['senha_alterada_em' => now()->subDays(200)])->save();

        $this->ligarPeriodica($rede, 45);
        $this->assertNull($this->motivo($usuario));

        $this->travel(45)->days();
        $this->travel(-1)->seconds();
        $this->assertNull($this->motivo($usuario));

        $this->travel(1)->seconds();
        $this->assertSame(MotivoTrocaDeSenha::Periodica, $this->motivo($usuario));
    }

    public function test_vence_pela_ultima_troca_da_pessoa(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $this->ligarPeriodica($rede, 45);

        $this->travel(10)->days();
        $this->trocarSenha($usuario);

        $this->travel(40)->days();
        $this->assertNull($this->motivo($usuario));
        $this->assertTrue($this->regra()->venceEm($usuario->refresh())?->equalTo(now()->addDays(5)));

        $this->travel(5)->days();
        $this->assertSame(MotivoTrocaDeSenha::Periodica, $this->motivo($usuario));
    }

    public function test_reduzir_o_periodo_nao_barra_ninguem_no_ato(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $usuario->forceFill(['senha_alterada_em' => now()->subDays(100)])->save();
        $rede->forceFill(['troca_senha_periodica' => true, 'troca_senha_dias' => 90, 'troca_senha_desde' => now()->subDays(80)])->save();
        $this->assertNull($this->motivo($usuario));

        // O contrato do item: mudar o periodo regrava o `desde`. Sem isso, 90 -> 30 barraria todo mundo.
        $rede->forceFill(['troca_senha_dias' => 30])->save();
        $this->assertSame(MotivoTrocaDeSenha::Periodica, $this->motivo($usuario));

        $rede->forceFill(['troca_senha_desde' => now()])->save();
        $this->assertNull($this->motivo($usuario));
    }

    public function test_aviso_aparece_a_7_dias_e_nao_a_8(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $this->ligarPeriodica($rede, 45);

        $this->travel(37)->days();
        $this->assertNull($this->regra()->aviso($usuario->refresh()));
        $this->assertFalse($this->regra()->podeTrocar($usuario));

        $this->travel(1)->days();
        $this->assertStringContainsString('Sua senha vence em 7 dias.', (string) $this->regra()->aviso($usuario->refresh()));
        $this->assertTrue($this->regra()->podeTrocar($usuario));

        $this->travel(6)->days();
        $this->assertStringContainsString('Sua senha vence em 1 dia.', (string) $this->regra()->aviso($usuario->refresh()));
    }

    public function test_pedido_agora_barra_quem_tem_senha_anterior(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $this->travel(1)->minutes();

        $vale = $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);

        $this->assertTrue($vale->equalTo(now()));
        $this->assertSame(MotivoTrocaDeSenha::PedidoDoAdmin, $this->motivo($usuario));
        $this->assertNull($this->regra()->aviso($usuario));
        $this->assertTrue($this->regra()->podeTrocar($usuario));
    }

    public function test_pedido_amanha_so_vale_da_meia_noite_de_sao_paulo(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        // 02:30 UTC do dia 22 = 23:30 do dia 21 em Sao Paulo: "amanha" e o dia 22 de la.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 02:30:00', 'UTC'));

        $vale = $this->regra()->pedir($rede, QuandoTrocarSenha::Amanha);

        $this->assertSame('2026-12-22 03:00:00', $vale->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($this->motivo($usuario));
        $this->assertStringContainsString('A partir de 22/12', (string) $this->regra()->aviso($usuario));

        $this->travelTo(CarbonImmutable::parse('2026-12-22 02:59:59', 'UTC'));
        $this->assertNull($this->motivo($usuario));

        $this->travelTo(CarbonImmutable::parse('2026-12-22 03:00:00', 'UTC'));
        $this->assertSame(MotivoTrocaDeSenha::PedidoDoAdmin, $this->motivo($usuario));
    }

    public function test_quem_trocou_depois_do_pedido_passa(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $this->travel(1)->minutes();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Amanha);

        // Trocou antes de o pedido valer (pelo Meu Perfil, por exemplo): ja esta livre.
        $this->travel(1)->minutes();
        $this->trocarSenha($usuario);
        $this->travel(2)->days();

        $this->assertNull($this->motivo($usuario));
        $this->assertNull($this->regra()->aviso($usuario));
    }

    public function test_usuario_criado_depois_do_pedido_passa(): void
    {
        ['rede' => $rede, 'empresa' => $empresa] = $this->criarRede();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);
        $this->travel(1)->minutes();

        $novo = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');

        $this->assertNull($this->motivo($novo));
    }

    public function test_pedido_vence_a_periodica_no_motivo(): void
    {
        ['rede' => $rede, 'usuario' => $usuario] = $this->criarRede();
        $this->ligarPeriodica($rede, 30);
        $this->travel(31)->days();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);

        $this->assertSame(MotivoTrocaDeSenha::PedidoDoAdmin, $this->motivo($usuario));
    }

    public function test_progresso_conta_so_ativos_da_rede_e_lista_quem_falta(): void
    {
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $bruno = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $bruno->forceFill(['nome' => 'Bruno Lima'])->save();
        $carla = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $carla->forceFill(['nome' => 'Carla Mendes'])->save();
        $inativo = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $inativo->forceFill(['ativo' => false])->save();
        $outraRede = $this->criarRede();

        $this->assertNull($this->regra()->progresso($rede));

        $this->travel(1)->minutes();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);
        $this->travel(1)->minutes();
        $this->trocarSenha($bruno);
        $this->trocarSenha($outraRede['usuario']);

        $progresso = $this->regra()->progresso($rede->refresh());

        $this->assertNotNull($progresso);
        $this->assertSame(3, $progresso['total']);
        $this->assertSame(1, $progresso['trocaram']);
        $this->assertSame([$admin->nome, 'Carla Mendes'], $progresso['faltam']); // ordem alfabetica ('Admin ...' antes)
        $this->assertSame(0, $progresso['mais']);
        $this->assertNull($this->regra()->progresso($outraRede['rede']));
    }

    public function test_progresso_ignora_usuario_excluido(): void
    {
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $excluido = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $excluido->forceFill(['nome' => 'Zeca Excluido'])->save();
        $excluido->delete();

        $this->travel(1)->minutes();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);

        $progresso = $this->regra()->progresso($rede->refresh());

        $this->assertNotNull($progresso);
        $this->assertSame(1, $progresso['total']);
        $this->assertSame([$admin->nome], $progresso['faltam']);
        $this->assertSame(1, $this->regra()->totalDaEquipe($rede));
    }

    public function test_progresso_lista_ate_10_nomes(): void
    {
        ['rede' => $rede, 'empresa' => $empresa] = $this->criarRede();
        foreach (range(1, 11) as $i) {
            $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        }
        $this->travel(1)->minutes();
        $this->regra()->pedir($rede, QuandoTrocarSenha::Agora);

        $progresso = $this->regra()->progresso($rede->refresh());

        $this->assertSame(12, $progresso['total']);
        $this->assertCount(10, $progresso['faltam']);
        $this->assertSame(2, $progresso['mais']);
    }
}
