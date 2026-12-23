<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SituacaoAprovacaoDesconto;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Pedido pendente de 8,70% (R$ 230,00 por R$ 210,00), na unidade padrao de quem pediu. A foto e so o
 * bastante para a tela desenhar: para gravar a venda, peca pela rota (trait PedeDesconto).
 *
 * @extends Factory<AprovacaoDeDesconto>
 */
class AprovacaoDeDescontoFactory extends Factory
{
    protected $model = AprovacaoDeDesconto::class;

    public function definition(): array
    {
        return [
            'solicitante_id' => UsuarioFactory::new(),
            'empresa_id' => fn (array $a) => Usuario::withoutGlobalScopes()->findOrFail($a['solicitante_id'])->empresa_id,
            'rede_id' => fn (array $a) => Empresa::withoutGlobalScopes()->findOrFail($a['empresa_id'])->rede_id,
            'tipo' => 'produto',
            'foto' => fn (array $a) => [
                'tipo' => 'produto', 'empresa_id' => $a['empresa_id'], 'cliente_id' => null, 'nome_cliente' => 'Maria Souza', 'data' => null,
                'linhas' => [['produto_id' => 1, 'nome_item' => 'Shampoo', 'quantidade' => 2, 'tabela' => 23000, 'cobrado' => 21000]],
                'servico' => null,
                'pagamento' => [
                    'condicao' => 'a_vista',
                    'recebimentos' => [['forma_pagamento_id' => 1, 'nome_forma' => 'Pix', 'valor' => 21000, 'parcelas_cartao' => null]],
                    'carne' => null,
                ],
            ],
            'impressao' => hash('sha256', Str::random(20)),
            'formulario' => ['tipo_venda' => 'produto'],
            'valor_tabela' => 230,
            'valor_cobrado' => 210,
            'percentual' => 8.70,
            'limite_solicitante' => 5,
            'motivo' => 'Cliente antiga',
            'situacao' => SituacaoAprovacaoDesconto::Pendente,
            'pedido_em' => now(),
            'expira_em' => now()->addMinutes(15),
        ];
    }

    /** Outro desconto: R$ `$cobrado` sobre a tabela de R$ `$tabela`. */
    public function valores(float $tabela, float $cobrado): static
    {
        return $this->state(fn () => [
            'valor_tabela' => $tabela,
            'valor_cobrado' => $cobrado,
            'percentual' => round(($tabela - $cobrado) * 100 / $tabela, 2),
        ]);
    }

    public function decidida(SituacaoAprovacaoDesconto $situacao, Usuario $por, ?string $motivo = null): static
    {
        return $this->state(fn () => [
            'situacao' => $situacao, 'aprovador_id' => $por->id, 'decidido_em' => now(), 'motivo_recusa' => $motivo,
        ]);
    }
}
