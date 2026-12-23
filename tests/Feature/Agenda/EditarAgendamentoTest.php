<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Enums\StatusAgendamento;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\{AgendamentoFactory, ClienteFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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

    /** O formulario devolve os campos como vieram: o termino antigo volta preenchido. */
    private function salvarFormulario(Agendamento $agendamento, array $mudancas): TestResponse
    {
        return $this->put(route('agenda.update', $agendamento), $mudancas + [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $agendamento->atendente_id,
            'inicio' => $agendamento->inicio->format('Y-m-d\TH:i'),
            'fim' => $agendamento->fim->format('Y-m-d\TH:i'),
        ]);
    }

    public function test_mudar_so_o_inicio_recalcula_o_termino_pela_duracao_do_servico(): void
    {
        $agendamento = $this->agendamento(); // 09:00 a 10:00, servico de 60 min

        $this->salvarFormulario($agendamento, ['inicio' => now()->addDays(2)->setTime(9, 30)->format('Y-m-d\TH:i')])
            ->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->setTime(10, 30)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_mudar_o_inicio_para_o_dia_anterior_nao_estica_o_atendimento(): void
    {
        $agendamento = $this->agendamento();

        $this->salvarFormulario($agendamento, ['inicio' => now()->addDay()->setTime(9, 0)->format('Y-m-d\TH:i')])
            ->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDay()->setTime(10, 0)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_mudar_o_inicio_para_o_dia_seguinte_nao_pede_para_redigitar_o_termino(): void
    {
        $agendamento = $this->agendamento();

        $this->salvarFormulario($agendamento, ['inicio' => now()->addDays(3)->setTime(9, 0)->format('Y-m-d\TH:i')])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(3)->setTime(10, 0)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_trocar_o_servico_recalcula_o_termino_pela_duracao_do_novo(): void
    {
        $agendamento = $this->agendamento();
        $curto = ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => 30]);

        $this->salvarFormulario($agendamento, ['servico_id' => $curto->id])->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->setTime(9, 30)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_salvar_sem_mexer_no_horario_mantem_o_termino_combinado(): void
    {
        // Encaixe de 90 min num servico de 60: mudar so a observacao nao encurta o atendimento.
        $agendamento = $this->agendamento();
        $agendamento->update(['fim' => now()->addDays(2)->setTime(10, 30)]);

        $this->salvarFormulario($agendamento->fresh(), ['observacoes' => 'Trazer o cartao'])->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->setTime(10, 30)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_termino_digitado_pela_pessoa_e_respeitado(): void
    {
        $agendamento = $this->agendamento();

        $this->salvarFormulario($agendamento, [
            'inicio' => now()->addDays(2)->setTime(9, 30)->format('Y-m-d\TH:i'),
            'fim' => now()->addDays(2)->setTime(11, 0)->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i'), $agendamento->fresh()->fim->format('Y-m-d H:i'));
    }

    public function test_edicao_nao_troca_a_unidade_do_agendamento(): void
    {
        $agendamento = $this->agendamento();
        $filial = $this->criarEmpresaExtra($this->rede->id, 'Filial');
        $deOutraRede = $this->criarRede('B')['empresa'];

        foreach ([$filial->id, $deOutraRede->id] as $outraUnidade) {
            $this->salvarFormulario($agendamento, ['empresa_id' => $outraUnidade, 'observacoes' => 'Tentou trocar']);
            $this->assertSame($this->empresa->id, $agendamento->fresh()->empresa_id);
        }
    }

    public function test_quem_nao_pode_editar_recebe_403(): void
    {
        $agendamento = $this->agendamento();
        $semPermissao = $this->criarUsuarioComum($this->rede, $this->empresa, 'Somente leitura');
        $this->actingAs($semPermissao);
        session(['empresas_atuais' => [$this->empresa->id]]);

        $this->salvarFormulario($agendamento, ['observacoes' => 'Sem permissao'])->assertForbidden();
        $this->get(route('agenda.edit', $agendamento))->assertForbidden();
        $this->assertNull($agendamento->fresh()->observacoes);
    }

    public function test_agendamento_de_outra_rede_nao_e_encontrado(): void
    {
        $outra = $this->criarRede('B');
        $alheio = AgendamentoFactory::new()->create([
            'rede_id' => $outra['rede']->id,
            'empresa_id' => $outra['empresa']->id,
            'atendente_id' => $outra['usuario']->id,
        ]);

        $this->put(route('agenda.update', $alheio), ['observacoes' => 'De fora'])->assertNotFound();
        $this->get(route('agenda.edit', $alheio))->assertNotFound();
        $this->assertNull(Agendamento::withoutGlobalScopes()->find($alheio->id)->observacoes);
    }

    public function test_agendamento_encerrado_nao_e_alterado_pela_edicao(): void
    {
        foreach ([StatusAgendamento::Finalizado, StatusAgendamento::Cancelado] as $status) {
            $agendamento = $this->agendamento();
            $agendamento->update(['status' => $status]);
            $outro = ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => 30]);

            // Tela de edicao aberta antes de finalizar/cancelar e salva depois.
            $this->salvarFormulario($agendamento->fresh(), ['servico_id' => $outro->id])
                ->assertSessionHas('erro', 'Agendamento finalizado ou cancelado não pode ser editado.');
            $this->assertSame($agendamento->servico_id, $agendamento->fresh()->servico_id, $status->value);

            $this->get(route('agenda.edit', $agendamento))
                ->assertRedirect()
                ->assertSessionHas('erro', 'Agendamento finalizado ou cancelado não pode ser editado.');
        }
    }
}
