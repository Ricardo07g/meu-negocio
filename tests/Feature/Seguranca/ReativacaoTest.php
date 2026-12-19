<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Seguranca\Services\SuspensaoDeConta;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Reativacao de conta suspensa pela gestao de usuarios (GuardaBot parte 2, fase B). */
class ReativacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    /** @return array{0: array{rede: Rede, empresa: Empresa, usuario: Usuario}, 1: Usuario} */
    private function cenarioComSuspenso(): array
    {
        $ctx = $this->criarRede('a');
        $alvo = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        app(SuspensaoDeConta::class)->suspender($alvo, 'automacao');
        $this->actingAs($ctx['usuario']);

        return [$ctx, $alvo->refresh()];
    }

    public function test_admin_reativa_usuario_suspenso(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();

        $this->post(route('usuarios.reativar', $alvo))
            ->assertRedirect()
            ->assertSessionHas('sucesso', 'Conta reativada.');

        $alvo->refresh();
        $this->assertFalse($alvo->estaSuspenso());
        $this->assertNull($alvo->motivo_suspensao);

        $linha = Activity::where('description', DescricaoAtividade::ContaReativada->value)->sole();
        $this->assertSame($alvo->id, $linha->subject_id);
        $this->assertSame($ctx['usuario']->id, $linha->causer_id);
    }

    public function test_nao_admin_recebe_403(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $this->actingAs($comum);

        $this->post(route('usuarios.reativar', $alvo))->assertForbidden();

        $this->assertTrue($alvo->refresh()->estaSuspenso());
    }

    public function test_admin_nao_reativa_a_si_mesmo(): void
    {
        $ctx = $this->criarRede('a');
        $this->actingAs($ctx['usuario']);

        $this->post(route('usuarios.reativar', $ctx['usuario']))->assertForbidden();
    }

    public function test_usuario_de_outra_rede_404(): void
    {
        $outra = $this->criarRede('b');
        $alvoB = $this->criarUsuarioComum($outra['rede'], $outra['empresa']);
        app(SuspensaoDeConta::class)->suspender($alvoB, 'automacao');
        auth()->logout();

        $a = $this->criarRede('a');
        $this->actingAs($a['usuario']);

        $this->post(route('usuarios.reativar', $alvoB))->assertNotFound();

        $this->assertTrue(Usuario::withoutGlobalScopes()->findOrFail($alvoB->id)->estaSuspenso());
    }

    public function test_reativacao_avisa_os_outros_admins(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();
        $outroAdmin = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');

        $this->post(route('usuarios.reativar', $alvo))->assertRedirect();

        $avisos = Mail::sent(AvisoDeSegurancaMailable::class, fn ($m) => $m->tipo === TipoAviso::UsuarioReativado);
        $this->assertCount(1, $avisos);
        $this->assertTrue($avisos->first()->hasTo($outroAdmin->email));
        $this->assertFalse($avisos->first()->hasTo($ctx['usuario']->email));
    }

    public function test_reativar_conta_nao_suspensa_nao_faz_nada(): void
    {
        $ctx = $this->criarRede('a');
        $alvo = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);
        $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Admin');
        $this->actingAs($ctx['usuario']);

        $this->post(route('usuarios.reativar', $alvo))
            ->assertRedirect()
            ->assertSessionHas('info');

        $this->assertSame(0, Activity::where('description', DescricaoAtividade::ContaReativada->value)->count());
        Mail::assertNothingSent();
    }

    public function test_lista_mostra_suspenso(): void
    {
        [, $alvo] = $this->cenarioComSuspenso();

        $this->get(route('usuarios.index'))
            ->assertOk()
            ->assertSee('Suspenso');

        app(SuspensaoDeConta::class)->reativar($alvo, auth()->user());

        $this->get(route('usuarios.index'))->assertOk()->assertDontSee('Suspenso');
    }

    public function test_edicao_mostra_o_alerta_e_o_botao_so_para_admin(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();

        $this->get(route('usuarios.edit', $alvo))
            ->assertOk()
            ->assertSee('Conta suspensa por segurança em')
            ->assertSee(route('usuarios.reativar', $alvo))
            ->assertSee('Reativar conta');

        // Conta nao suspensa: sem alerta nem botao.
        $this->get(route('usuarios.edit', $ctx['usuario']))
            ->assertOk()
            ->assertDontSee('Conta suspensa por segurança em')
            ->assertDontSee('Reativar conta');
    }

    /** O app roda em UTC; a tela mostra o horario no fuso de exibicao, o mesmo do e-mail do aviso. */
    public function test_edicao_mostra_o_horario_da_suspensao_no_fuso_de_exibicao(): void
    {
        [, $alvo] = $this->cenarioComSuspenso();
        $alvo->forceFill(['suspenso_em' => Carbon::parse('2026-12-19 13:30:00', 'UTC')])->save();

        $this->get(route('usuarios.edit', $alvo))
            ->assertOk()
            ->assertSee('Conta suspensa por segurança em 19/12/2026 10:30');
    }

    public function test_gate_recusa_quem_nao_e_admin_do_sistema(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();
        $comum = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);

        $this->assertTrue($ctx['usuario']->can('reativar-usuario', $alvo));
        $this->assertFalse($comum->can('reativar-usuario', $alvo));
    }

    // ---------------------------------------------------------------- servico atomico

    public function test_servico_reativar_e_no_op_quando_nao_suspenso(): void
    {
        $ctx = $this->criarRede('a');
        $alvo = $this->criarUsuarioComum($ctx['rede'], $ctx['empresa']);

        $this->assertFalse(app(SuspensaoDeConta::class)->reativar($alvo, $ctx['usuario']));

        $this->assertSame(0, Activity::where('description', DescricaoAtividade::ContaReativada->value)->count());
    }

    public function test_reativacao_concorrente_so_vale_para_uma_chamada(): void
    {
        [$ctx, $alvo] = $this->cenarioComSuspenso();
        $primeira = Usuario::withoutGlobalScopes()->findOrFail($alvo->id);
        $segunda = Usuario::withoutGlobalScopes()->findOrFail($alvo->id);

        $this->assertTrue(app(SuspensaoDeConta::class)->reativar($primeira, $ctx['usuario']));
        $this->assertFalse(app(SuspensaoDeConta::class)->reativar($segunda, $ctx['usuario']));

        $this->assertFalse($primeira->estaSuspenso());
        $this->assertSame(1, Activity::where('description', DescricaoAtividade::ContaReativada->value)->count());
    }
}
