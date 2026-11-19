<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\{Descritor, Formatador, Registro};
use App\Modules\Caixa\Models\Caixa as Modelo;
use App\Modules\Conta\Models\Conta;
use App\Modules\Usuario\Models\Usuario;

final class Caixa extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'o caixa';
    }

    public function campos(): array
    {
        return [
            'data' => 'a data',
            'saldo_abertura' => 'o saldo de abertura',
            'saldo_fechamento' => 'o saldo de fechamento',
            'status' => 'a situação',
            'observacao' => 'a observação',
            'fechado_em' => 'o horário do fechamento',
            'fechado_por' => 'o responsável pelo fechamento',
            'usuario_id' => 'o responsável pela abertura',
            'conta_id' => 'a conta',
        ];
    }

    public function dinheiro(): array
    {
        return ['saldo_abertura', 'saldo_fechamento'];
    }

    public function referencias(): array
    {
        return ['conta_id' => Conta::class, 'usuario_id' => Usuario::class, 'fechado_por' => Usuario::class];
    }

    public function peso(): int
    {
        return 70;
    }

    public function verboDaCriacao(): string
    {
        return 'abriu';
    }

    protected function colunasDaIdentificacao(): array
    {
        return ['data', 'saldo_abertura', 'saldo_fechamento'];
    }

    protected function verbosDeStatus(): array
    {
        return ['fechado' => 'fechou', 'aberto' => 'reabriu'];
    }

    /** "de 18/11/2026". */
    public function identificacao(Registro $registro): string
    {
        $data = $registro->texto('data');

        return $data !== null ? "de {$data}" : $registro->numero();
    }

    /** No fechamento, o que foi contado na gaveta; na abertura, o troco inicial. */
    public function destaque(Registro $registro): ?string
    {
        $saldo = $registro->valor('saldo_fechamento') ?? $registro->valor('saldo_abertura');

        return $saldo !== null ? Formatador::dinheiro($saldo) : null;
    }
}
