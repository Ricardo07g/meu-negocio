<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Registro};
use App\Modules\Tenant\Models\HorarioAtendimento as Modelo;
use App\Modules\Usuario\Models\Usuario;

final class HorarioAtendimento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o horário de atendimento';
    }

    public function campos(): array
    {
        return [
            'dia_semana' => 'o dia da semana',
            'hora_inicio' => 'o início',
            'hora_fim' => 'o fim',
            'usuario_id' => 'o profissional',
            'ativo' => 'ativo',
        ];
    }

    public function referencias(): array
    {
        return ['usuario_id' => Usuario::class];
    }

    public function traducoes(): array
    {
        return ['dia_semana' => Modelo::DIAS];
    }

    public function peso(): int
    {
        return 10;
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['dia_semana', 'usuario_id'];
    }

    /** "de Segunda" ou "de Segunda de Maria". */
    public function identificacao(Registro $registro): string
    {
        $dia = $registro->texto('dia_semana');
        $profissional = $registro->texto('usuario_id');

        return ($dia !== null ? "de {$dia}" : $registro->numero()).($profissional !== null ? " de {$profissional}" : '');
    }
}
