<?php

declare(strict_types=1);

namespace App\Modules\Agenda\Services;

use App\Enums\{MotivoSemCobranca, StatusAgendamento};
use App\Exceptions\NegocioException;
use App\Modules\Agenda\Actions\{CancelarAgendamentoAction, CriarAgendamentoAction, FinalizarAgendamentoAction, VerificarDisponibilidadeAction};
use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Servico\Models\Servico;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

class AgendamentoService
{
    public function __construct(
        private CriarAgendamentoAction $criarAgendamento,
        private CancelarAgendamentoAction $cancelarAgendamento,
        private FinalizarAgendamentoAction $finalizarAgendamento,
        private VerificarDisponibilidadeAction $verificarDisponibilidade,
    ) {}

    public function listar(): Collection
    {
        return Agendamento::with(['cliente', 'servico', 'atendente'])->get();
    }

    /** @return Collection<int, Agendamento> */
    public function listarPorPeriodo(Carbon $inicio, Carbon $fim): Collection
    {
        // `pagamento` alimenta a situacao financeira exibida no calendario.
        return Agendamento::with(['cliente', 'servico', 'atendente', 'pagamento'])
            ->where('inicio', '>=', $inicio)
            ->where('inicio', '<=', $fim)
            ->orderBy('inicio')
            ->get();
    }

    public function buscar(int $id): Agendamento
    {
        return Agendamento::with(['cliente', 'servico', 'atendente'])->findOrFail($id);
    }

    public function criar(AgendamentoData $data): Agendamento
    {
        return $this->criarAgendamento->executar($data);
    }

    /**
     * Reagenda pelo formulario completo.
     *
     * Passa pelo mesmo validador das outras portas (conflito + expediente) e
     * recalcula o fim pela duracao do servico quando o inicio ou o servico muda
     * e a pessoa nao escolheu outro termino: antes, mudar so o inicio deixava o
     * fim antigo no lugar — que podia acabar ANTES do novo inicio. Sem mudar o
     * horario, o termino combinado (um encaixe mais longo, por exemplo) fica.
     *
     * A unidade nasce na criacao e nao muda aqui: `empresa_id` nunca e gravado.
     */
    public function atualizar(Agendamento $agendamento, AgendamentoData $data, bool $forcarHorario = false): Agendamento
    {
        $this->garantirEditavel($agendamento);

        $campos = array_filter(Arr::except($data->toArray(), ['empresa_id']), fn ($v) => $v !== null);

        $inicio = $data->inicio ?? $agendamento->inicio;
        $servicoId = (int) ($data->servico_id ?? $agendamento->servico_id);
        $mudouHorario = $inicio->format('Y-m-d H:i') !== $agendamento->inicio->format('Y-m-d H:i')
            || $servicoId !== (int) $agendamento->servico_id;

        $fim = $data->fim ?? ($mudouHorario
            ? $inicio->copy()->addMinutes(Servico::findOrFail($servicoId)->duracao)
            : $agendamento->fim);

        $campos['fim'] = $fim;
        $campos['fora_expediente'] = $this->verificarDisponibilidade->executar(
            empresaId: (int) $agendamento->empresa_id,
            atendenteId: (int) ($data->atendente_id ?? $agendamento->atendente_id),
            inicio: $inicio,
            fim: $fim,
            ignorarId: $agendamento->id,
            forcarHorario: $forcarHorario,
        );

        $agendamento->update($campos);

        return $agendamento->fresh();
    }

    /** Finalizado ou cancelado nao muda pela edicao (a tela pode ter sido aberta antes). */
    public function garantirEditavel(Agendamento $agendamento): void
    {
        if (in_array($agendamento->status, [StatusAgendamento::Finalizado, StatusAgendamento::Cancelado], true)) {
            throw new NegocioException('Agendamento finalizado ou cancelado não pode ser editado.');
        }
    }

    public function cancelar(Agendamento $agendamento): Agendamento
    {
        return $this->cancelarAgendamento->executar($agendamento);
    }

    public function confirmar(Agendamento $agendamento): Agendamento
    {
        $agendamento->update(['status' => StatusAgendamento::Confirmado]);

        return $agendamento->fresh();
    }

    public function finalizar(Agendamento $agendamento, ?MotivoSemCobranca $motivoSemCobranca = null): Agendamento
    {
        return $this->finalizarAgendamento->executar($agendamento, $motivoSemCobranca);
    }

    public function listarPorData(Carbon $data): Collection
    {
        return Agendamento::with(['cliente', 'servico', 'atendente'])
            ->whereDate('inicio', $data)
            ->orderBy('inicio')
            ->get();
    }

    public function listarPorAtendente(int $atendenteId, Carbon $data): Collection
    {
        return Agendamento::with(['cliente', 'servico'])
            ->where('atendente_id', $atendenteId)
            ->whereDate('inicio', $data)
            ->orderBy('inicio')
            ->get();
    }
}
