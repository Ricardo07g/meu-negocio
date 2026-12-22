<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\{DescricaoAtividade, TipoAtor};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MotivoDoEncerramento, TipoAviso};
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Tenant\Models\Rede;
use Database\Factories\AutorizacaoDeComputadorFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Saida de emergencia do suporte (ADR-0035): o Admin perdeu o acesso ao e-mail e a nenhum computador
 * autorizado, ou a rede inteira parou. Desliga a exigencia de uma rede, com motivo na trilha.
 */
class DesligarComputadorAutorizadoComandoTest extends TestCase
{
    use RefreshDatabase;

    private const COMANDO = 'seguranca:desligar-computador-autorizado';

    private function pergunta(Rede $rede): string
    {
        return "Desligar a exigência de computador autorizado da rede {$rede->nome} (#{$rede->id})?";
    }

    public function test_sem_motivo_falha(): void
    {
        $rede = $this->criarRede()['rede'];
        $rede->forceFill(['computador_autorizado' => true])->save();

        $this->artisan(self::COMANDO, ['rede' => $rede->id])->assertFailed();

        $this->assertTrue($rede->refresh()->computador_autorizado);
    }

    public function test_rede_inexistente_falha(): void
    {
        $this->artisan(self::COMANDO, ['rede' => 999999, '--motivo' => 'Chamado 1'])
            ->expectsOutputToContain('Nenhuma rede com esse número.')
            ->assertFailed();
    }

    public function test_rede_com_o_item_desligado_avisa_e_nao_grava(): void
    {
        $rede = $this->criarRede()['rede'];

        $this->artisan(self::COMANDO, ['rede' => $rede->id, '--motivo' => 'Chamado 1'])
            ->expectsOutputToContain('não exige computador autorizado')
            ->assertFailed();

        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado->value)->count());
    }

    public function test_desliga_com_motivo_na_trilha_avisa_os_admins_e_a_equipe_volta_a_entrar(): void
    {
        Mail::fake();
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $outroAdmin = $this->criarUsuarioComum($rede, $empresa, PerfilAcesso::ADMIN);
        $comum = $this->criarUsuarioComum($rede, $empresa);
        $rede->forceFill(['computador_autorizado' => true])->save();
        $pedido = AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $comum->id]);
        auth()->logout();
        $alteracoesAntes = Atividade::withoutGlobalScopes()->where('subject_type', $rede->getMorphClass())->where('description', 'updated')->count();

        $this->artisan(self::COMANDO, ['rede' => $rede->id, '--motivo' => 'Chamado 123: Admin sem acesso ao e-mail', '--operador' => 'ana.suporte'])
            ->expectsConfirmation($this->pergunta($rede), 'yes')
            ->expectsOutputToContain('Exigência desligada.')
            ->assertSuccessful();
        // Os avisos saem por defer(): no Artisan de verdade, ao fim do comando (CommandFinished).
        app(DeferredCallbackCollection::class)->invoke();

        $this->assertFalse($rede->refresh()->computador_autorizado);

        $atividade = Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado->value)->sole();
        $this->assertNull($atividade->causer_id);
        $this->assertSame($rede->id, (int) $atividade->rede_id);
        $this->assertSame('Chamado 123: Admin sem acesso ao e-mail', $atividade->properties['motivo']);
        $this->assertSame('ana.suporte', $atividade->properties['operador']);

        $this->assertSame(MotivoDoEncerramento::ItemDesligado, $pedido->refresh()->motivo_encerramento);

        // So a linha do suporte: nada de "O sistema alterou a rede" ao lado.
        $this->assertSame($alteracoesAntes, Atividade::withoutGlobalScopes()->where('subject_type', $rede->getMorphClass())->where('description', 'updated')->count());

        $linha = app(Narrador::class)->narrar(collect([$atividade]), (int) $rede->id)->sole();
        $this->assertSame(TipoAtor::Suporte, $linha->tipoAtor);
        $this->assertStringStartsWith('O suporte desligou a exigência de computador autorizado', $linha->frase);

        $avisados = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ComputadorAutorizadoAlterado)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->sort()->values()->all();
        $this->assertSame(collect([$admin->email, $outroAdmin->email])->sort()->values()->all(), $avisados);

        // Sem cracha nenhum, a pessoa comum volta a entrar.
        $this->actingAs($comum->fresh());
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_responder_nao_mantem_tudo(): void
    {
        $rede = $this->criarRede()['rede'];
        $rede->forceFill(['computador_autorizado' => true])->save();

        $this->artisan(self::COMANDO, ['rede' => $rede->id, '--motivo' => 'teste'])
            ->expectsConfirmation($this->pergunta($rede), 'no')
            ->assertFailed();

        $this->assertTrue($rede->refresh()->computador_autorizado);
    }
}
