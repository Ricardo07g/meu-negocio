<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use App\Modules\Conta\Models\Conta;
use App\Modules\FormaPagamento\Models\FormaPagamento as Modelo;

final class FormaPagamento extends Descritor
{
    public function modelo(): string
    {
        return Modelo::class;
    }

    public function entidade(): string
    {
        return 'a forma de pagamento';
    }

    public function campoNome(): string
    {
        return 'nome';
    }

    public function campos(): array
    {
        return [
            'nome' => 'o nome',
            'tipo' => 'o tipo',
            'conta_destino_id' => 'a conta de destino',
            'ativo' => 'ativa',
            'taxa_percentual' => 'a taxa',
            'permite_parcelas' => 'permite parcelar',
            'max_parcelas' => 'o máximo de parcelas',
            'dias_liquidacao' => 'os dias para liquidação',
            'gera_recebivel' => 'gera recebível',
            'antecipacao_automatica' => 'antecipação automática',
            'taxa_antecipacao_mensal' => 'a taxa de antecipação ao mês',
        ];
    }

    public function percentuais(): array
    {
        return ['taxa_percentual', 'taxa_antecipacao_mensal'];
    }

    public function referencias(): array
    {
        return ['conta_destino_id' => Conta::class];
    }

    public function peso(): int
    {
        return 50;
    }

    public function verboDaCriacao(): string
    {
        return 'cadastrou';
    }
}
