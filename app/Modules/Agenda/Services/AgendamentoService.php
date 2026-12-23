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
use Illuminate\Support\Facades\DB;

class AgendamentoService
{
    public const ENCERRADO = 'Agendamento finalizado ou cancelado não pode ser editado.';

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
     * - Relida travada, numa transacao: a edicao pode chegar depois de alguem finalizar ou cancelar
     *   (a rota leu o agendamento antes da validacao e das consultas de disponibilidade).
     * - O termino e gravado como chega (o script da tela o acompanha quando o inicio ou o servico
     *   muda); vazio, sai da duracao do servico. Termino antes do inicio e recusado.
     * - A unidade nasce na criacao e nao muda aqui: `empresa_id` nunca e gravado.
     * - Atendimento ja vendido (titulo ou venda em etapas) nao troca servico nem cliente: o titulo
     *   ficaria com o valor e o cliente antigos.
     * - A observacao e do formulario inteiro: apagada, limpa o registro.
     * - Mesmo horario e mesmo atendente nao passam de novo pelo validador: nao ha horario novo a
     *   ocupar, e o encaixe ja autorizado continua marcado como esta.
     */
    public function atualizar(Agendamento $agendamento, AgendamentoData $data, bool $forcarHorario = false): Agendamento
    {
        return DB::transaction(function () use ($agendamento, $data, $forcarHorario): Agendamento {
            $agendamento = Agendamento::query()->lockForUpdate()->findOrFail($agendamento->getKey());
            $this->garantirEditavel($agendamento);

            $inicio = $data->inicio ?? $agendamento->inicio;
            $servicoId = (int) ($data->servico_id ?? $agendamento->servico_id);
            $clienteId = (int) ($data->cliente_id ?? $agendamento->cliente_id);
            $atendenteId = (int) ($data->atendente_id ?? $agendamento->atendente_id);

            if (($servicoId !== (int) $agendamento->servico_id || $clienteId !== (int) $agendamento->cliente_id)
                && ($agendamento->venda_etapas_id !== null || $agendamento->foiCobrado())) {
                throw new NegocioException('Atendimento já vendido: o serviço e o cliente não mudam pela agenda.');
            }

            $fim = $data->fim ?? ($data->inicio
                ? $inicio->copy()->addMinutes(Servico::findOrFail($servicoId)->duracao)
                : $agendamento->fim);

            if ($fim->lte($inicio)) {
                throw new NegocioException('O término precisa ser depois do início.');
            }

            $campos = array_filter(Arr::except($data->toArray(), ['empresa_id', 'observacoes']), fn ($v) => $v !== null);
            $campos['observacoes'] = $data->observacoes;
            $campos['fim'] = $fim;

            $mesmoHorario = $inicio->format('Y-m-d H:i') === $agendamento->inicio->format('Y-m-d H:i')
                && $fim->format('Y-m-d H:i') === $agendamento->fim->format('Y-m-d H:i')
                && $atendenteId === (int) $agendamento->atendente_id;

            if (! $mesmoHorario) {
                $campos['fora_expediente'] = $this->verificarDisponibilidade->executar(
                    empresaId: (int) $agendamento->empresa_id,
                    atendenteId: $atendenteId,
                    inicio: $inicio,
                    fim: $fim,
                    ignorarId: $agendamento->id,
                    forcarHorario: $forcarHorario,
                );
            }

            $agendamento->update($campos);

            return $agendamento->fresh();
        });
    }

    /** Finalizado ou cancelado nao muda pela edicao nem pelo calendario (a tela pode ser de antes). */
    public function podeEditar(Agendamento $agendamento): bool
    {
        return ! in_array($agendamento->status, [StatusAgendamento::Finalizado, StatusAgendamento::Cancelado], true);
    }

    public function garantirEditavel(Agendamento $agendamento): void
    {
        if (! $this->podeEditar($agendamento)) {
            throw new NegocioException(self::ENCERRADO);
        }
    }

    public function cancelar(Agendamento $agendamento): Agendamento
    {
        return $this->cancelarAgendamento->executar($agendamento);
    }

    public function confirmar(Agendamento $agendamento): Agendamento
    {
        // Popup do calendario aberto antes de finalizar/cancelar: confirmado de novo, um finalizado
        // poderia ser cancelado e ter o pagamento estornado.
        if ($agendamento->status !== StatusAgendamento::Agendado) {
            throw new NegocioException('Somente agendamentos com status "agendado" podem ser confirmados.');
        }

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
