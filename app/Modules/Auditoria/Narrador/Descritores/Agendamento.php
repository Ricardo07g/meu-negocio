<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Agenda\Models\Agendamento as Modelo;
use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaEtapas;

final class Agendamento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o agendamento';
    }

    public function campos(): array
    {
        return [
            'cliente_id' => 'o cliente',
            'servico_id' => 'o serviço',
            'atendente_id' => 'o atendente',
            'inicio' => 'o início',
            'fim' => 'o fim',
            'status' => 'a situação',
            'observacoes' => 'as observações',
            'motivo_sem_cobranca' => 'o motivo sem cobrança',
            'fora_expediente' => 'o encaixe fora do expediente',
            'venda_etapas_id' => 'a venda em etapas',
        ];
    }

    public function horariosMarcados(): array
    {
        return ['inicio', 'fim'];
    }

    public function referencias(): array
    {
        return [
            'cliente_id' => Cliente::class,
            'servico_id' => Servico::class,
            'atendente_id' => Usuario::class,
            'venda_etapas_id' => VendaEtapas::class,
        ];
    }

    public function peso(): int
    {
        return 90;
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['cliente_id', 'servico_id', 'inicio'];
    }

    protected function verbosDeStatus(): array
    {
        return ['confirmado' => 'confirmou', 'cancelado' => 'cancelou', 'finalizado' => 'finalizou'];
    }

    /** "de Ana (Corte, 20/11/2026 14:00)". */
    public function identificacao(Registro $registro): string
    {
        $cliente = $registro->texto('cliente_id');
        $detalhes = array_filter([$registro->texto('servico_id'), $registro->texto('inicio')]);

        return ($cliente !== null ? "de {$cliente}" : $registro->numero())
            .($detalhes !== [] ? ' ('.implode(', ', $detalhes).')' : '');
    }
}
