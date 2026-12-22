<?php

declare(strict_types=1);

namespace Tests\Feature\Agenda;

use App\Enums\StatusAgendamento;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\AgendamentoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A agenda so oferece a acao que a rota aceita.
 *
 * A view entrega ao `calendar.js` as permissoes da pessoa (`data-permissoes`): `criar`
 * (agenda.criar-rapido), `editar` (confirmar, finalizar, reagendar), `cancelar` e `cobrar`
 * ("Finalizar e cobrar" abre a venda em modo cobranca, que pede criar e editar). O JSON do
 * calendario trava o arrasto de quem nao pode reagendar. Os perfis abaixo espelham os de
 * exemplo: Recepcao (ve/cria/edita/cancela), Profissional (ve/edita/cancela) e so leitura.
 */
class AcoesDaAgendaPorPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $contexto = $this->criarRedeAutenticada();
        $this->rede = $contexto['rede'];
        $this->empresa = $contexto['empresa'];
        $this->admin = $contexto['usuario'];
    }

    /** @param list<string> $permissoes */
    private function entrarComPermissoes(string $perfil, array $permissoes): void
    {
        $this->garantirRole($perfil, $this->rede)->syncPermissions($permissoes);
        $usuario = $this->criarUsuarioComum($this->rede, $this->empresa, $perfil);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->empresa->id]]);
    }

    private function telaDaAgenda(): TestResponse
    {
        return $this->get(route('agenda.index'))->assertOk();
    }

    /** O atributo exatamente como o `calendar.js` le (`JSON.parse(dataset.permissoes)`). */
    private function atributoDePermissoes(bool $criar, bool $editar, bool $cancelar, bool $cobrar): string
    {
        return "data-permissoes='".json_encode(compact('criar', 'editar', 'cancelar', 'cobrar'))."'";
    }

    public function test_recepcao_recebe_todas_as_acoes_da_agenda(): void
    {
        $this->entrarComPermissoes('Recepcao', ['agendamento.ver', 'agendamento.criar', 'agendamento.editar', 'agendamento.cancelar']);

        $this->telaDaAgenda()
            ->assertSee($this->atributoDePermissoes(criar: true, editar: true, cancelar: true, cobrar: true), false)
            ->assertSee('Novo Agendamento')
            ->assertSee('id="modalNovoAgendamento"', false);
    }

    public function test_profissional_nao_cria_nem_cobra_mas_edita_e_cancela(): void
    {
        $this->entrarComPermissoes('Profissional', ['agendamento.ver', 'agendamento.editar', 'agendamento.cancelar']);

        $this->telaDaAgenda()
            ->assertSee($this->atributoDePermissoes(criar: false, editar: true, cancelar: true, cobrar: false), false)
            // Sem `criar`, nem o botao da sidebar nem o modal existem.
            ->assertDontSee('Novo Agendamento')
            ->assertDontSee('id="modalNovoAgendamento"', false);
    }

    public function test_quem_so_ve_a_agenda_nao_recebe_acao_nenhuma(): void
    {
        $this->entrarComPermissoes('Consulta', ['agendamento.ver']);

        $this->telaDaAgenda()
            ->assertSee($this->atributoDePermissoes(criar: false, editar: false, cancelar: false, cobrar: false), false)
            ->assertDontSee('Novo Agendamento');
    }

    public function test_cobrar_exige_criar_alem_de_editar(): void
    {
        // Editar sem criar: finaliza sem cobrar, mas a venda em modo cobranca recusaria.
        $this->entrarComPermissoes('So Edita', ['agendamento.ver', 'agendamento.editar']);

        $this->telaDaAgenda()
            ->assertSee($this->atributoDePermissoes(criar: false, editar: true, cancelar: false, cobrar: false), false);
    }

    public function test_admin_recebe_todas_as_acoes_da_agenda(): void
    {
        $this->telaDaAgenda()
            ->assertSee($this->atributoDePermissoes(criar: true, editar: true, cancelar: true, cobrar: true), false)
            ->assertSee('Novo Agendamento');
    }

    public function test_alterar_expediente_exige_ver_e_editar_unidades(): void
    {
        $this->entrarComPermissoes('Gerente Parcial', ['agendamento.ver', 'empresa.editar']);

        // O menu lateral pode ter o proprio link para unidades: a checagem e pelo botao.
        $this->telaDaAgenda()
            ->assertDontSee('Alterar expediente');

        $this->entrarComPermissoes('Gerente', ['agendamento.ver', 'empresa.ver', 'empresa.editar']);

        $this->telaDaAgenda()
            ->assertSee('Alterar expediente');
    }

    public function test_quem_nao_edita_recebe_atendimentos_travados_no_calendario(): void
    {
        AgendamentoFactory::new()->create([
            'rede_id' => $this->rede->id,
            'empresa_id' => $this->empresa->id,
            'atendente_id' => $this->admin->id,
            'inicio' => '2026-09-22 10:00:00',
            'fim' => '2026-09-22 11:00:00',
            'status' => StatusAgendamento::Agendado,
        ]);
        $janela = ['start' => '2026-09-21 00:00:00', 'end' => '2026-09-27 23:59:59'];

        $this->entrarComPermissoes('Consulta', ['agendamento.ver']);
        $this->getJson(route('agenda.json', $janela))
            ->assertOk()
            ->assertJsonPath('events.0.isReadOnly', true);

        $this->entrarComPermissoes('Profissional', ['agendamento.ver', 'agendamento.editar']);
        $this->getJson(route('agenda.json', $janela))
            ->assertOk()
            ->assertJsonPath('events.0.isReadOnly', false);
    }
}
