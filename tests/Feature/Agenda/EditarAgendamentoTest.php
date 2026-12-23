<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\{AgendamentoFactory, ClienteFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Salvar a edicao do agendamento pelo formulario (`agenda.update`). O campo de data e hora do
 * formulario e um `datetime-local`, que o navegador envia como `Y-m-d\TH:i` (sem segundos nem fuso):
 * o salvar precisa aceitar esse formato e gravar o horario como digitado (relogio de parede, ADR-0036).
 */
class EditarAgendamentoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
    }

    private function agendamento(int $duracao = 60): Agendamento
    {
        return AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->rede->id])->id,
            'servico_id' => ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => $duracao])->id,
            'atendente_id' => $this->admin->id,
            'inicio' => now()->addDays(2)->setTime(9, 0),
            'fim' => now()->addDays(2)->setTime(10, 0),
        ]);
    }

    public function test_salvar_a_edicao_pelo_formulario_remarca_o_atendimento(): void
    {
        $agendamento = $this->agendamento();
        $novoInicio = now()->addDays(3)->setTime(14, 30);

        $this->put(route('agenda.update', $agendamento), [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $agendamento->atendente_id,
            'inicio' => $novoInicio->format('Y-m-d\TH:i'),
            'fim' => $novoInicio->copy()->addMinutes(45)->format('Y-m-d\TH:i'),
            'observacoes' => 'Cliente pediu a tarde',
        ])
            ->assertRedirect(route('agenda.index'))
            ->assertSessionHas('sucesso', 'Agendamento atualizado.');

        $agendamento->refresh();
        $this->assertSame($novoInicio->format('Y-m-d H:i:s'), $agendamento->inicio->format('Y-m-d H:i:s'));
        $this->assertSame($novoInicio->copy()->addMinutes(45)->format('Y-m-d H:i:s'), $agendamento->fim->format('Y-m-d H:i:s'));
        $this->assertSame('Cliente pediu a tarde', $agendamento->observacoes);
    }

    public function test_salvar_sem_o_termino_recalcula_pela_duracao_do_servico(): void
    {
        $agendamento = $this->agendamento(duracao: 90);
        $novoInicio = now()->addDays(4)->setTime(8, 0);

        // O navegador manda o datetime-local vazio como texto vazio.
        $this->put(route('agenda.update', $agendamento), [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $agendamento->atendente_id,
            'inicio' => $novoInicio->format('Y-m-d\TH:i'),
            'fim' => '',
        ])
            ->assertRedirect(route('agenda.index'))
            ->assertSessionHas('sucesso', 'Agendamento atualizado.');

        $agendamento->refresh();
        $this->assertSame($novoInicio->format('Y-m-d H:i:s'), $agendamento->inicio->format('Y-m-d H:i:s'));
        $this->assertSame($novoInicio->copy()->addMinutes(90)->format('Y-m-d H:i:s'), $agendamento->fim->format('Y-m-d H:i:s'));
    }
}
