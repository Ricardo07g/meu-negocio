<?php

declare(strict_types=1);

namespace App\Modules\Venda\Actions;

use App\Enums\{StatusAgendamento, StatusVendaEtapas};
use App\Exceptions\{ConflitoAgendamentoException, ForaDoExpedienteException};
use App\Modules\Agenda\Actions\VerificarDisponibilidadeAction;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\VenderEtapasData;
use App\Modules\Venda\Models\VendaEtapas;
use App\Support\Venda\CalculoDoDesconto;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class VenderEtapasAction
{
    public function __construct(private VerificarDisponibilidadeAction $verificarDisponibilidade) {}

    /**
     * @param  bool  $forcarHorario  encaixe fora do expediente (exige permissão no caller)
     * @param  CalculoDoDesconto|null  $calculo  desconto/acrescimo sobre a tabela proporcional (sem ele, nao grava)
     */
    public function executar(VenderEtapasData $data, bool $forcarHorario = false, ?CalculoDoDesconto $calculo = null): VendaEtapas
    {
        return DB::transaction(function () use ($data, $forcarHorario, $calculo) {
            $venda = VendaEtapas::create([
                'cliente_id' => $data->cliente_id,
                'servico_id' => $data->servico_id,
                'atendente_id' => $data->atendente_id,
                // Data representativa da venda = primeira sessao (coluna NOT NULL,
                // exibida no _venda_card). As datas de cada etapa ficam nos agendamentos.
                'data' => Carbon::parse($data->datas[0]),
                'valor_total' => $data->valor_total,
                'desconto' => $calculo?->descontoBruto() ?? 0,
                'acrescimo' => $calculo?->acrescimoBruto() ?? 0,
                'qtd_etapas' => count($data->datas),
                'status' => StatusVendaEtapas::Ativo,
            ]);

            foreach ($this->conferirSessoes($data, (int) $venda->empresa_id, $forcarHorario) as ['inicio' => $inicio, 'fim' => $fim, 'encaixe' => $encaixe]) {
                Agendamento::create([
                    'cliente_id' => $data->cliente_id,
                    'servico_id' => $data->servico_id,
                    'atendente_id' => $data->atendente_id,
                    'venda_etapas_id' => $venda->id,
                    'inicio' => $inicio,
                    'fim' => $fim,
                    'status' => StatusAgendamento::Agendado,
                    'fora_expediente' => $encaixe,
                ]);
            }

            return $venda;
        });
    }

    /**
     * Todas as sessoes cabem na agenda? Devolve o horario de cada uma; senao, recusa dizendo TODAS as
     * datas com problema de uma vez, em vez de reprovar uma por vez e obrigar o vendedor a descobrir
     * o resto por tentativa. Nao grava nada: o pedido de aprovacao de desconto confere por aqui antes
     * de pedir (ADR-0040).
     *
     * @return list<array{inicio: Carbon, fim: Carbon, encaixe: bool}>
     *
     * @throws ConflitoAgendamentoException|ForaDoExpedienteException
     */
    public function conferirSessoes(VenderEtapasData $data, int $empresaId, bool $forcarHorario = false): array
    {
        $servico = Servico::findOrFail($data->servico_id);
        $sessoes = [];
        $conflitos = [];
        $foraDoExpediente = [];

        foreach ($data->datas as $index => $dataStr) {
            $inicio = Carbon::parse($dataStr.' '.($data->horarios[$index] ?? $data->horario));
            $fim = $inicio->copy()->addMinutes($servico->duracao);
            $quando = $inicio->format('d/m/Y').' às '.$inicio->format('H:i');

            // Duas sessoes DESTA venda no mesmo horario: ainda nao estao na agenda para a consulta achar.
            foreach ($sessoes as $outra) {
                if ($inicio->lt($outra['fim']) && $fim->gt($outra['inicio'])) {
                    $conflitos[] = $quando;

                    continue 2;
                }
            }

            try {
                $encaixe = $this->verificarDisponibilidade->executar(
                    empresaId: $empresaId,
                    atendenteId: (int) $data->atendente_id,
                    inicio: $inicio,
                    fim: $fim,
                    forcarHorario: $forcarHorario,
                );
            } catch (ConflitoAgendamentoException) {
                $conflitos[] = $quando;

                continue;
            } catch (ForaDoExpedienteException) {
                $foraDoExpediente[] = $quando;

                continue;
            }

            $sessoes[] = ['inicio' => $inicio, 'fim' => $fim, 'encaixe' => $encaixe];
        }

        if ($conflitos !== []) {
            throw new ConflitoAgendamentoException(sprintf(
                '%s já está com a agenda ocupada em: %s. Ajuste a data ou o horário dessas sessões para concluir a venda.',
                Usuario::findOrFail($data->atendente_id)->nome,
                implode('; ', $conflitos),
            ));
        }

        if ($foraDoExpediente !== []) {
            throw new ForaDoExpedienteException(sprintf(
                'Fora do expediente da unidade em: %s. Ajuste essas sessões ou peça a quem pode autorizar o encaixe.',
                implode('; ', $foraDoExpediente),
            ));
        }

        return $sessoes;
    }
}
