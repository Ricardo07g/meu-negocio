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
 * Inativo sai das listas de profissionais para agendamento e venda NOVOS (ADR-0038, spec 8.8); o que
 * ja foi gravado com ele continua aparecendo, abre e pode ser remarcado.
 */
class AtendenteInativoNaAgendaTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $inativo;

    protected function setUp(): void
    {
        parent::setUp();

        ['rede' => $this->rede, 'empresa' => $this->empresa] = $this->criarRedeAutenticada();
        $this->inativo = $this->criarUsuarioComum($this->rede, $this->empresa, 'Profissional');
        $this->inativo->forceFill(['nome' => 'Carla Dias', 'ativo' => false])->saveQuietly();
    }

    public function test_scope_dos_atendentes_deixa_o_inativo_de_fora(): void
    {
        $this->assertNotContains($this->inativo->id, Usuario::atendentesDaEmpresa($this->empresa->id)->pluck('id')->all());
        $this->assertContains($this->inativo->id, Usuario::atendentesDaEmpresa($this->empresa->id, incluirInativos: true)->pluck('id')->all());
    }

    public function test_inativo_nao_aparece_para_agendamento_novo(): void
    {
        $this->get(route('agenda.index'))->assertOk()
            ->assertViewHas('atendentes', fn ($lista) => ! $lista->contains('id', $this->inativo->id));

        $this->postJson(route('agenda.criar-rapido'), [
            'cliente_id' => ClienteFactory::new()->create(['rede_id' => $this->rede->id])->id,
            'servico_id' => ServicoFactory::new()->create(['rede_id' => $this->rede->id, 'duracao' => 60])->id,
            'atendente_id' => $this->inativo->id,
            'inicio' => now()->addDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
        ])->assertUnprocessable();

        $this->assertSame(0, Agendamento::count());
    }

    public function test_calendario_mostra_o_inativo_com_a_marca(): void
    {
        $calendarios = $this->getJson(route('agenda.json', [
            'start' => now()->startOfWeek()->toDateString(),
            'end' => now()->endOfWeek()->toDateString(),
        ]))->assertOk()->json('calendars');

        $this->assertContains('Carla Dias (inativo)', array_column($calendarios, 'name'));
    }

    public function test_inativo_nao_aparece_na_venda_nova_mas_fica_no_filtro(): void
    {
        $this->get(route('vendas.create'))->assertOk()
            ->assertViewHas('atendentes', fn ($lista) => ! $lista->contains('id', $this->inativo->id));

        $this->get(route('vendas.index'))->assertOk()->assertSee('Carla Dias (inativo)');
    }

    public function test_agendamento_antigo_do_inativo_abre_e_mantem_o_atendente(): void
    {
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'atendente_id' => $this->inativo->id,
            'inicio' => now()->addDays(2)->setTime(9, 0),
            'fim' => now()->addDays(2)->setTime(10, 0),
        ]);

        $this->get(route('agenda.edit', $agendamento))->assertOk()
            ->assertSee('Carla Dias (inativo)');

        // Remarcar sem trocar o atendente: a validacao aceita quem ja atende, mesmo inativo.
        $this->put(route('agenda.update', $agendamento), [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $this->inativo->id,
            'inicio' => now()->addDays(3)->setTime(9, 0)->format('Y-m-d\TH:i'),
            'fim' => now()->addDays(3)->setTime(10, 0)->format('Y-m-d\TH:i'),
        ])->assertRedirect(route('agenda.index'))->assertSessionHas('sucesso');

        $agendamento->refresh();
        $this->assertSame($this->inativo->id, $agendamento->atendente_id);
        $this->assertSame(now()->addDays(3)->setTime(9, 0)->format('Y-m-d H:i'), $agendamento->inicio->format('Y-m-d H:i'));
    }

    public function test_cobrar_atendimento_do_inativo_mantem_o_atendente_na_lista(): void
    {
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'atendente_id' => $this->inativo->id,
            'inicio' => now()->subHour(),
            'fim' => now(),
        ]);

        $this->get(route('vendas.create', ['agendamento' => $agendamento->id]))->assertOk()
            ->assertViewHas('atendentes', fn ($lista) => $lista->contains('id', $this->inativo->id));
    }

    public function test_quem_deixou_de_atender_nao_vem_escolhido_na_edicao(): void
    {
        // Ativo, mas desmarcou "realiza atendimentos": a validacao nao o aceita mais (so o inativo
        // que ainda opera a unidade passa), entao a edicao nao o traz escolhido.
        $saiu = $this->criarUsuarioComum($this->rede, $this->empresa, 'Profissional');
        $saiu->forceFill(['nome' => 'Bruno Lima'])->saveQuietly();
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'atendente_id' => $saiu->id,
            'inicio' => now()->addDays(2)->setTime(9, 0),
            'fim' => now()->addDays(2)->setTime(10, 0),
        ]);
        $saiu->forceFill(['atende' => false])->saveQuietly();

        $this->get(route('agenda.edit', $agendamento))->assertOk()->assertDontSee('Bruno Lima');
    }

    public function test_editar_agendamento_nao_aceita_trocar_para_outro_inativo(): void
    {
        $outroInativo = $this->criarUsuarioComum($this->rede, $this->empresa, 'Profissional');
        $outroInativo->forceFill(['ativo' => false])->saveQuietly();
        $agendamento = AgendamentoFactory::new()->create([
            'empresa_id' => $this->empresa->id,
            'rede_id' => $this->rede->id,
            'atendente_id' => $this->inativo->id,
            'inicio' => now()->addDays(2)->setTime(9, 0),
            'fim' => now()->addDays(2)->setTime(10, 0),
        ]);

        $this->put(route('agenda.update', $agendamento), [
            'cliente_id' => $agendamento->cliente_id,
            'servico_id' => $agendamento->servico_id,
            'atendente_id' => $outroInativo->id,
            'inicio' => now()->addDays(3)->setTime(9, 0)->format('Y-m-d H:i:s'),
        ])->assertSessionHasErrors('atendente_id');
    }
}
