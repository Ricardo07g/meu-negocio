<?php

declare(strict_types=1);

namespace Tests\Feature\Usuario;

use App\Exceptions\NegocioException;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{ParteDaConfirmacao, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Services\UsuarioService;
use Database\Factories\AgendamentoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\LigaConfirmacao;
use Tests\TestCase;

/**
 * Ativar e inativar pela lista de usuarios (ADR-0038, spec 8.8) e a trava do ultimo Admin (8.9):
 * a rede nunca fica sem um Admin ativo, ninguem se inativa nem se exclui.
 */
class AtivarUsuarioTest extends TestCase
{
    use LigaConfirmacao, RefreshDatabase;

    private const MSG_ULTIMO_ADMIN = 'A rede precisa de pelo menos um Admin ativo.';

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    private Usuario $comum;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
        $this->comum = $this->criarUsuarioComum($this->rede, $this->empresa, 'Recepcao');
        $this->comum->forceFill(['nome' => 'Bia Souza'])->saveQuietly();
    }

    private function alternar(Usuario $alvo, bool $ativo): TestResponse
    {
        return $this->patchJson(route('usuarios.ativo', $alvo), ['ativo' => $ativo]);
    }

    private function service(): UsuarioService
    {
        return app(UsuarioService::class);
    }

    // ── Interruptor ───────────────────────────────────────────────────────

    public function test_inativar_e_reativar_pela_lista(): void
    {
        $this->alternar($this->comum, false)->assertOk()
            ->assertJson(['ativo' => false, 'mensagem' => 'Conta de Bia Souza inativada.']);
        $this->assertFalse($this->comum->refresh()->ativo);

        $this->alternar($this->comum, true)->assertOk()
            ->assertJson(['ativo' => true, 'mensagem' => 'Conta de Bia Souza ativada de novo.']);
        $this->assertTrue($this->comum->refresh()->ativo);
    }

    public function test_inativado_sai_na_proxima_acao(): void
    {
        $this->alternar($this->comum, false)->assertOk();

        $this->actingAs($this->comum->refresh());
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_recusa_inativar_a_si_mesmo(): void
    {
        $this->alternar($this->admin, false)->assertUnprocessable()
            ->assertJson(['message' => 'Você não pode inativar a sua própria conta. Peça a outro Admin.']);

        $this->assertTrue($this->admin->refresh()->ativo);
    }

    public function test_dois_admins_inativando_um_ao_outro_sobra_um(): void
    {
        $outro = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);

        // Pedidos simultaneos chegam um depois do outro na trava: o segundo ve o primeiro gravado.
        $this->service()->definirAtivo($this->admin, $outro, false);

        try {
            $this->service()->definirAtivo($outro->refresh(), $this->admin, false);
            $this->fail('O segundo pedido deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertSame(self::MSG_ULTIMO_ADMIN, $e->getMessage());
        }

        $this->assertTrue($this->admin->refresh()->ativo);
    }

    public function test_reativar_admin_nao_passa_pela_trava(): void
    {
        $outro = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $outro->forceFill(['ativo' => false])->saveQuietly();

        $this->alternar($outro, true)->assertOk();

        $this->assertTrue($outro->refresh()->ativo);
    }

    public function test_fora_da_alcada_recebe_403(): void
    {
        $outroAdmin = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $this->actingAs($this->comum);

        $this->alternar($outroAdmin, false)->assertForbidden();
        $this->assertTrue($outroAdmin->refresh()->ativo);
    }

    public function test_outra_rede_nao_alcanca(): void
    {
        auth()->logout();
        ['empresa' => $empresaB, 'usuario' => $adminB] = $this->criarRede('b');
        $this->actingAs($adminB);
        session(['empresas_atuais' => [$empresaB->id]]);

        $this->alternar($this->comum, false)->assertNotFound();
        $this->assertTrue($this->comum->refresh()->ativo);
    }

    public function test_parte_usuarios_marcada_pede_confirmacao_no_interruptor(): void
    {
        $this->ligarConfirmacao($this->rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->alternar($this->comum, false)->assertStatus(423);
        $this->assertTrue($this->comum->refresh()->ativo);
    }

    // ── Trilha e avisos ───────────────────────────────────────────────────

    public function test_linhas_proprias_na_trilha(): void
    {
        $this->alternar($this->comum, false)->assertOk();
        $this->alternar($this->comum, true)->assertOk();

        $inativou = Activity::where('description', DescricaoAtividade::InativouUsuario->value)->sole();
        $this->assertSame($this->admin->id, (int) $inativou->causer_id);
        $this->assertSame($this->comum->id, (int) $inativou->subject_id);
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::AtivouUsuario->value)->count());

        // A linha generica de alteracao nao repete o fato.
        $this->assertSame(0, Activity::where('log_name', 'alteracoes')->where('subject_id', $this->comum->id)
            ->where('description', 'updated')->count());

        $this->get(route('auditoria.index'))->assertOk()->assertSee("inativou a conta de 'Bia Souza'");
    }

    public function test_inativar_admin_avisa_os_outros_admins(): void
    {
        Mail::fake();
        $alvo = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $terceiro = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);

        $this->alternar($alvo, false)->assertOk();

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::AdminInativado)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$terceiro->email], $avisados);
    }

    public function test_inativar_usuario_comum_nao_avisa_os_admins(): void
    {
        Mail::fake();

        $this->alternar($this->comum, false)->assertOk();

        Mail::assertNothingSent();
    }

    // ── Lista ─────────────────────────────────────────────────────────────

    public function test_lista_mostra_o_interruptor_e_trava_o_proprio(): void
    {
        $html = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-ativo-usuario="'.$this->comum->id.'"[^>]*data-url="'.preg_quote(route('usuarios.ativo', $this->comum), '#').'"#', $html);
        $this->assertMatchesRegularExpression('#data-ativo-usuario="'.$this->admin->id.'"[^>]*disabled#', $html);
        $this->assertStringContainsString('Ativo', $html);
    }

    public function test_lista_nao_oferece_excluir_a_propria_conta(): void
    {
        // Botao e rota dizem a mesma coisa (ADR-0035): o servico recusa excluir a si mesmo.
        $html = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('action="'.route('usuarios.destroy', $this->admin).'"', $html);
        $this->assertStringContainsString('action="'.route('usuarios.destroy', $this->comum).'"', $html);
    }

    public function test_lista_traz_a_contagem_de_agendamentos_futuros(): void
    {
        $base = ['empresa_id' => $this->empresa->id, 'rede_id' => $this->rede->id, 'atendente_id' => $this->comum->id];
        AgendamentoFactory::new()->create($base + ['inicio' => now()->addDay(), 'fim' => now()->addDay()->addHour()]);
        AgendamentoFactory::new()->confirmado()->create($base + ['inicio' => now()->addDays(3), 'fim' => now()->addDays(3)->addHour()]);
        AgendamentoFactory::new()->cancelado()->create($base + ['inicio' => now()->addDays(2), 'fim' => now()->addDays(2)->addHour()]);
        AgendamentoFactory::new()->create($base + ['inicio' => now()->subDays(2), 'fim' => now()->subDays(2)->addHour()]);

        $this->assertSame(2, $this->service()->agendamentosFuturos($this->comum));

        $html = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-ativo-usuario="'.$this->comum->id.'"[^>]*data-futuros="2"#', $html);
    }

    public function test_quem_nao_e_admin_conta_so_os_agendamentos_das_unidades_que_ve(): void
    {
        $empresaB = $this->criarEmpresaExtra($this->rede->id, 'Unidade B');
        $alvo = $this->criarUsuarioComum($this->rede, $this->empresa, 'Profissional');
        $alvo->empresas()->attach($empresaB->id, ['rede_id' => $this->rede->id]);
        $gerente = $this->criarUsuarioComum($this->rede, $this->empresa, 'Gerente');
        $this->garantirRole('Gerente', $this->rede)->givePermissionTo(['usuario.ver', 'usuario.editar']);

        $base = ['rede_id' => $this->rede->id, 'atendente_id' => $alvo->id];
        AgendamentoFactory::new()->create($base + ['empresa_id' => $this->empresa->id, 'inicio' => now()->addDay(), 'fim' => now()->addDay()->addHour()]);
        AgendamentoFactory::new()->create($base + ['empresa_id' => $empresaB->id, 'inicio' => now()->addDays(2), 'fim' => now()->addDays(2)->addHour()]);
        AgendamentoFactory::new()->create($base + ['empresa_id' => $empresaB->id, 'inicio' => now()->addDays(3), 'fim' => now()->addDays(3)->addHour()]);

        // O Admin conta a rede toda.
        $html = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-ativo-usuario="'.$alvo->id.'"[^>]*data-futuros="3"#', $html);

        // Quem nao e Admin ve so a unidade dele: a agenda da Unidade B nao aparece no numero.
        $this->actingAs($gerente->fresh());
        session(['empresas_atuais' => [$this->empresa->id]]);
        $html = (string) $this->get(route('usuarios.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-ativo-usuario="'.$alvo->id.'"[^>]*data-futuros="1"#', $html);
    }

    public function test_contagem_comeca_no_inicio_de_hoje(): void
    {
        // As 15h, o atendimento das 9h de hoje ainda marcado conta ("a partir de hoje"); o de ontem, nao.
        $this->travelTo(now()->startOfDay()->setTime(15, 0));
        $base = ['empresa_id' => $this->empresa->id, 'rede_id' => $this->rede->id, 'atendente_id' => $this->comum->id];
        AgendamentoFactory::new()->create($base + ['inicio' => now()->setTime(9, 0), 'fim' => now()->setTime(10, 0)]);
        AgendamentoFactory::new()->create($base + ['inicio' => now()->subDay()->setTime(9, 0), 'fim' => now()->subDay()->setTime(10, 0)]);

        $this->assertSame(1, $this->service()->agendamentosFuturos($this->comum));
    }

    public function test_inativar_mantem_os_agendamentos_futuros(): void
    {
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id, 'rede_id' => $this->rede->id, 'atendente_id' => $this->comum->id,
            'inicio' => now()->addDay(), 'fim' => now()->addDay()->addHour(),
        ]);

        $this->alternar($this->comum, false)->assertOk();

        $this->assertSame($this->comum->id, Agendamento::find($agendamento->id)->atendente_id);
    }

    public function test_inativo_continua_ocupando_assento(): void
    {
        $antes = $this->empresa->contarUsuarios();

        $this->alternar($this->comum, false)->assertOk();

        $this->assertSame($antes, $this->empresa->refresh()->contarUsuarios());
    }

    // ── Excluir e rebaixar ────────────────────────────────────────────────

    public function test_recusa_excluir_a_si_mesmo(): void
    {
        $this->from(route('usuarios.index'))->delete(route('usuarios.destroy', $this->admin))
            ->assertRedirect(route('usuarios.index'))
            ->assertSessionHas('erro', 'Você não pode excluir a sua própria conta. Peça a outro Admin.');

        $this->assertNotNull(Usuario::find($this->admin->id));
    }

    public function test_recusa_excluir_o_ultimo_admin_ativo(): void
    {
        $outro = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);
        $this->admin->forceFill(['ativo' => false])->saveQuietly();

        try {
            $this->service()->excluir($this->admin, $outro);
            $this->fail('Excluir o ultimo Admin ativo deveria ser recusado.');
        } catch (NegocioException $e) {
            $this->assertSame(self::MSG_ULTIMO_ADMIN, $e->getMessage());
        }

        $this->assertNotNull(Usuario::find($outro->id));
    }

    public function test_excluir_outro_admin_com_admin_sobrando_e_aceito(): void
    {
        $outro = $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);

        $this->delete(route('usuarios.destroy', $outro))->assertRedirect(route('usuarios.index'));

        $this->assertNull(Usuario::find($outro->id));
    }

    public function test_recusa_tirar_o_admin_do_ultimo_admin(): void
    {
        $this->from(route('usuarios.edit', $this->admin))
            ->put(route('usuarios.update', $this->admin), [
                'nome' => $this->admin->nome,
                'email' => $this->admin->email,
                'papel' => 'Recepcao',
                'empresas' => [$this->empresa->id],
            ])
            ->assertRedirect(route('usuarios.edit', $this->admin))
            ->assertSessionHas('erro', self::MSG_ULTIMO_ADMIN);

        $this->assertTrue($this->admin->refresh()->ehAdminDoSistema());
    }

    public function test_tirar_o_proprio_admin_com_outro_admin_ativo_e_aceito(): void
    {
        $this->criarUsuarioComum($this->rede, $this->empresa, PerfilAcesso::ADMIN);

        $this->put(route('usuarios.update', $this->admin), [
            'nome' => $this->admin->nome,
            'email' => $this->admin->email,
            'papel' => 'Recepcao',
            'empresas' => [$this->empresa->id],
        ])->assertRedirect(route('usuarios.index'));

        $this->assertFalse($this->admin->refresh()->ehAdminDoSistema());
    }

    public function test_inativar_pela_edicao_passa_pelas_mesmas_regras(): void
    {
        $this->from(route('usuarios.edit', $this->admin))
            ->put(route('usuarios.update', $this->admin), [
                'nome' => $this->admin->nome,
                'email' => $this->admin->email,
                'papel' => PerfilAcesso::ADMIN,
                'ativo' => false,
            ])
            ->assertSessionHas('erro', 'Você não pode inativar a sua própria conta. Peça a outro Admin.');

        $this->assertTrue($this->admin->refresh()->ativo);
    }
}
