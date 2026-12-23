<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Enums\{StatusAgendamento, StatusVendaEtapas};
use App\Exceptions\NegocioException;
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Agenda\Services\AgendamentoService;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Tenant\Services\ExpedienteService;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaEtapas;
use Carbon\Carbon;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Salvar a edicao do agendamento pelo formulario (`agenda.update`). O campo de data e hora do
 * formulario e um `datetime-local`, que o navegador envia como `Y-m-d\TH:i` (sem segundos nem fuso):
 * o salvar precisa aceitar esse formato e gravar o horario como digitado (relogio de parede, ADR-0036).
 *
 * O termino que chega e gravado como veio — o script da tela o acompanha quando o inicio ou o servico
 * muda (clique real no PR) — e, vazio, sai da duracao do servico.
 */
class EditarAgendamentoTest extends TestCase
{
    use RefreshDatabase;

    private const ENCERRADO = 'Agendamento finalizado ou cancelado não pode ser editado.';

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'empresa' => $this->empresa, 'usuario' => $this->admin] = $this->criarRedeAutenticada();
    }

    private function agendamento(int $duracao = 60, array $atributos = []): Agendamento
    {
        return AgendamentoFactory::new()->create($atributos + [
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->rede->id])->id,
            'servico_id' => ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => $duracao])->id,
            'atendente_id' => $this->admin->id,
            'inicio' => now()->addDays(2)->setTime(9, 0),
            'fim' => now()->addDays(2)->setTime(10, 0),
        ]);
    }

    /** O formulario devolve os campos como vieram. */
    private function salvarFormulario(Agendamento $agendamento, array $mudancas): TestResponse
    {
        return $this->put(route('agenda.update', $agendamento), $mudancas + [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $agendamento->atendente_id,
            'inicio' => $agendamento->inicio->format('Y-m-d\TH:i'),
            'fim' => $agendamento->fim->format('Y-m-d\TH:i'),
            'observacoes' => $agendamento->observacoes,
        ]);
    }

    private function horario(Agendamento $agendamento): string
    {
        $agendamento->refresh();

        return $agendamento->inicio->format('Y-m-d H:i').' a '.$agendamento->fim->format('Y-m-d H:i');
    }

    private function recepcaoQueEdita(): Usuario
    {
        $recepcao = $this->criarUsuarioComum($this->rede, $this->empresa, 'Recepcao');
        $recepcao->givePermissionTo(['agendamento.ver', 'agendamento.editar']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($recepcao);
        session(['empresas_atuais' => [$this->empresa->id]]);

        return $recepcao;
    }

    // ── Salvar ─────────────────────────────────────────────────────────────────

    public function test_salvar_a_edicao_pelo_formulario_remarca_o_atendimento(): void
    {
        $agendamento = $this->agendamento();
        $novoInicio = now()->addDays(3)->setTime(14, 30);

        $this->salvarFormulario($agendamento, [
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
        $this->salvarFormulario($agendamento, ['inicio' => $novoInicio->format('Y-m-d\TH:i'), 'fim' => ''])
            ->assertRedirect(route('agenda.index'));

        $this->assertSame($novoInicio->format('Y-m-d H:i').' a '.$novoInicio->copy()->addMinutes(90)->format('Y-m-d H:i'), $this->horario($agendamento));
    }

    public function test_apagar_o_termino_sem_mudar_o_inicio_tambem_recalcula(): void
    {
        $agendamento = $this->agendamento(duracao: 60, atributos: ['fim' => now()->addDays(2)->setTime(10, 30)]);

        $this->salvarFormulario($agendamento, ['fim' => ''])->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->format('Y-m-d').' 09:00 a '.now()->addDays(2)->format('Y-m-d').' 10:00', $this->horario($agendamento));
    }

    public function test_mudar_o_inicio_mantendo_o_termino_grava_o_que_a_tela_mostra(): void
    {
        $agendamento = $this->agendamento(); // 09:00 a 10:00, servico de 60 min

        $this->salvarFormulario($agendamento, ['inicio' => now()->addDays(2)->setTime(9, 30)->format('Y-m-d\TH:i')])
            ->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->format('Y-m-d').' 09:30 a '.now()->addDays(2)->format('Y-m-d').' 10:00', $this->horario($agendamento));
    }

    public function test_salvar_sem_mexer_no_horario_mantem_o_termino_combinado(): void
    {
        // Encaixe de 90 min num servico de 60: mudar so a observacao nao encurta o atendimento.
        $agendamento = $this->agendamento(atributos: ['fim' => now()->addDays(2)->setTime(10, 30)]);

        $this->salvarFormulario($agendamento, ['observacoes' => 'Trazer o cartao'])->assertRedirect(route('agenda.index'));

        $this->assertSame(now()->addDays(2)->format('Y-m-d').' 09:00 a '.now()->addDays(2)->format('Y-m-d').' 10:30', $this->horario($agendamento));
    }

    public function test_termino_antes_do_inicio_e_recusado(): void
    {
        $agendamento = $this->agendamento();
        $antes = $this->horario($agendamento);

        // Sem o inicio, o `after:inicio` da validacao nao tem com o que comparar.
        $this->put(route('agenda.update', $agendamento), [
            'inicio' => '',
            'fim' => now()->addDays(2)->setTime(8, 0)->format('Y-m-d\TH:i'),
        ])->assertSessionHas('erro', 'O término precisa ser depois do início.');

        $this->assertSame($antes, $this->horario($agendamento));
    }

    public function test_tela_de_edicao_leva_a_duracao_de_cada_servico_para_o_termino_acompanhar(): void
    {
        $agendamento = $this->agendamento(duracao: 45);

        $this->get(route('agenda.edit', $agendamento))->assertOk()
            ->assertSee('data-agenda-edicao', false)
            ->assertSee('data-duracao="45"', false);
    }

    public function test_apagar_a_observacao_limpa_o_registro(): void
    {
        $agendamento = $this->agendamento(atributos: ['observacoes' => 'Alergia a amônia']);

        $this->salvarFormulario($agendamento, ['observacoes' => ''])->assertRedirect(route('agenda.index'));

        $this->assertNull($agendamento->fresh()->observacoes);
    }

    // ── Unidade, permissao e isolamento ────────────────────────────────────────

    public function test_edicao_nao_troca_a_unidade_do_agendamento(): void
    {
        $agendamento = $this->agendamento();
        $filial = $this->criarEmpresaExtra($this->rede->id, 'Filial');
        $deOutraRede = $this->criarRede('B')['empresa'];

        foreach ([$filial->id, $deOutraRede->id] as $outraUnidade) {
            $this->salvarFormulario($agendamento, ['empresa_id' => $outraUnidade, 'observacoes' => "Tentou {$outraUnidade}"])
                ->assertRedirect(route('agenda.index'));
            $this->assertSame($this->empresa->id, $agendamento->fresh()->empresa_id);
            $this->assertSame("Tentou {$outraUnidade}", $agendamento->fresh()->observacoes);
        }
    }

    public function test_edicao_so_aceita_atendente_da_unidade_do_agendamento(): void
    {
        $agendamento = $this->agendamento();
        $filial = $this->criarEmpresaExtra($this->rede->id, 'Filial');
        $daFilial = $this->criarUsuarioComum($this->rede, $filial, 'Profissional');
        $daFilial->forceFill(['nome' => 'Bruno da Filial'])->saveQuietly();
        // "Todas as empresas": sem unidade em contexto, a lista e a regra nao podem cair na rede inteira.
        session(['empresas_atuais' => [$this->empresa->id, $filial->id]]);

        $this->get(route('agenda.edit', $agendamento))->assertOk()->assertDontSee('Bruno da Filial');
        $this->salvarFormulario($agendamento, ['atendente_id' => $daFilial->id])->assertSessionHasErrors('atendente_id');
        $this->assertSame($this->admin->id, $agendamento->fresh()->atendente_id);
    }

    public function test_quem_so_ve_a_agenda_recebe_403_ao_editar(): void
    {
        $agendamento = $this->agendamento();
        $soVe = $this->criarUsuarioComum($this->rede, $this->empresa, 'Somente leitura');
        $soVe->givePermissionTo(['agendamento.ver']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($soVe);
        session(['empresas_atuais' => [$this->empresa->id]]);

        $this->get(route('agenda.show', $agendamento))->assertOk();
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

    // ── Encerrado e ja vendido ─────────────────────────────────────────────────

    public function test_salvar_edicao_de_encerrado_volta_ao_detalhe_com_o_aviso(): void
    {
        foreach ([StatusAgendamento::Finalizado, StatusAgendamento::Cancelado] as $status) {
            $agendamento = $this->agendamento(atributos: ['status' => $status]);
            $outro = ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => 30]);

            // Tela de edicao aberta antes de finalizar/cancelar e salva depois: o "voltar" da
            // resposta nao pode ser a propria edicao (que recusaria de novo, em laco).
            $this->from(route('agenda.edit', $agendamento))
                ->put(route('agenda.update', $agendamento), ['servico_id' => $outro->id, 'observacoes' => 'Tarde demais'])
                ->assertRedirect(route('agenda.show', $agendamento))
                ->assertSessionHas('erro', self::ENCERRADO);
            $this->assertSame($agendamento->servico_id, $agendamento->fresh()->servico_id, $status->value);

            $this->from(route('agenda.edit', $agendamento))->get(route('agenda.edit', $agendamento))
                ->assertRedirect(route('agenda.show', $agendamento))
                ->assertSessionHas('erro', self::ENCERRADO);
        }
    }

    public function test_edicao_que_chega_depois_de_finalizar_e_recusada(): void
    {
        $agendamento = $this->agendamento();
        $lidoAntes = Agendamento::findOrFail($agendamento->id); // como na rota, antes da validacao
        Agendamento::whereKey($agendamento->id)->update(['status' => StatusAgendamento::Finalizado->value]);

        try {
            app(AgendamentoService::class)->atualizar($lidoAntes, AgendamentoData::from(['observacoes' => 'Atrasada']));
            $this->fail('A edicao deveria ter sido recusada.');
        } catch (NegocioException $e) {
            $this->assertSame(self::ENCERRADO, $e->getMessage());
        }

        $this->assertNull($agendamento->fresh()->observacoes);
    }

    public function test_atendimento_ja_cobrado_nao_troca_servico_nem_cliente(): void
    {
        $agendamento = $this->agendamento();
        PagamentoFactory::new()->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $agendamento->cliente_id,
            'agendamento_id' => $agendamento->id,
        ]);
        $outroServico = ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => 30]);
        $outroCliente = ClienteFactory::new()->create(['rede_id' => $this->rede->id]);

        foreach ([['servico_id' => $outroServico->id], ['cliente_id' => $outroCliente->id]] as $troca) {
            $this->salvarFormulario($agendamento, $troca)
                ->assertSessionHas('erro', 'Atendimento já vendido: o serviço e o cliente não mudam pela agenda.');
        }
        $this->assertSame([$agendamento->servico_id, $agendamento->cliente_id], [$agendamento->fresh()->servico_id, $agendamento->fresh()->cliente_id]);

        // Remarcar continua valendo.
        $this->salvarFormulario($agendamento, ['inicio' => now()->addDays(2)->setTime(11, 0)->format('Y-m-d\TH:i'), 'fim' => now()->addDays(2)->setTime(12, 0)->format('Y-m-d\TH:i')])
            ->assertRedirect(route('agenda.index'));
        $this->assertSame(now()->addDays(2)->format('Y-m-d').' 11:00 a '.now()->addDays(2)->format('Y-m-d').' 12:00', $this->horario($agendamento));
    }

    public function test_sessao_de_venda_em_etapas_nao_troca_servico_nem_cliente(): void
    {
        $agendamento = $this->agendamento();
        $venda = VendaEtapas::create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $this->admin->id,
            'data' => now()->format('Y-m-d'),
            'valor_total' => 200.00,
            'qtd_etapas' => 2,
            'status' => StatusVendaEtapas::Ativo,
        ]);
        $agendamento->update(['venda_etapas_id' => $venda->id]);

        $this->salvarFormulario($agendamento->fresh(), ['servico_id' => ServicoFactory::new()->create(['rede_id' => $this->rede->id])->id])
            ->assertSessionHas('erro', 'Atendimento já vendido: o serviço e o cliente não mudam pela agenda.');
        $this->assertSame($agendamento->servico_id, $agendamento->fresh()->servico_id);
    }

    public function test_tela_do_atendimento_ja_cobrado_trava_servico_e_cliente(): void
    {
        $agendamento = $this->agendamento();
        PagamentoFactory::new()->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $agendamento->cliente_id,
            'agendamento_id' => $agendamento->id,
        ]);

        $this->get(route('agenda.edit', $agendamento))->assertOk()
            ->assertSee('name="servico_id" disabled', false)
            ->assertSee('name="cliente_id" disabled', false)
            ->assertSee('Atendimento já vendido');
    }

    // ── Expediente e conflito (unidade com o expediente padrao, como em producao) ─

    private function comExpedientePadrao(): void
    {
        app(ExpedienteService::class)->semearPadrao($this->rede->id, $this->empresa->id);
        $this->travelTo(Carbon::parse('2027-01-04 08:00:00')); // segunda-feira
    }

    public function test_encaixe_editado_sem_mudar_o_horario_nao_pede_a_permissao_de_encaixe(): void
    {
        $this->comExpedientePadrao();
        // Sabado atende das 08:00 as 12:00: 13:00 foi um encaixe autorizado.
        $encaixe = $this->agendamento(atributos: [
            'inicio' => Carbon::parse('2027-01-09 13:00:00'),
            'fim' => Carbon::parse('2027-01-09 14:00:00'),
            'fora_expediente' => true,
        ]);
        $this->recepcaoQueEdita();

        $this->salvarFormulario($encaixe, ['observacoes' => 'Cliente confirmou'])
            ->assertRedirect(route('agenda.index'));

        $this->assertSame('Cliente confirmou', $encaixe->fresh()->observacoes);
        $this->assertTrue($encaixe->fresh()->fora_expediente);
    }

    public function test_mover_para_fora_do_expediente_sem_a_permissao_e_recusado(): void
    {
        $this->comExpedientePadrao();
        $agendamento = $this->agendamento(atributos: ['inicio' => Carbon::parse('2027-01-05 10:00:00'), 'fim' => Carbon::parse('2027-01-05 11:00:00')]);
        $this->recepcaoQueEdita();

        $this->salvarFormulario($agendamento, ['inicio' => '2027-01-05T20:00', 'fim' => '2027-01-05T21:00'])
            ->assertSessionHas('erro', fn (string $erro) => str_starts_with($erro, 'Fora do expediente'));

        $this->assertSame('2027-01-05 10:00 a 2027-01-05 11:00', $this->horario($agendamento));
    }

    public function test_mover_para_horario_ocupado_do_atendente_e_recusado(): void
    {
        $this->comExpedientePadrao();
        $agendamento = $this->agendamento(atributos: ['inicio' => Carbon::parse('2027-01-05 10:00:00'), 'fim' => Carbon::parse('2027-01-05 11:00:00')]);
        $this->agendamento(atributos: ['inicio' => Carbon::parse('2027-01-05 11:00:00'), 'fim' => Carbon::parse('2027-01-05 12:00:00')]);

        $this->salvarFormulario($agendamento, ['inicio' => '2027-01-05T10:30', 'fim' => '2027-01-05T11:30'])
            ->assertSessionHas('erro');

        $this->assertSame('2027-01-05 10:00 a 2027-01-05 11:00', $this->horario($agendamento));
    }
}
