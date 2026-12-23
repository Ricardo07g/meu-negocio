<?php

declare(strict_types=1);

namespace App\Modules\Pagamento\Models;

use App\Enums\{CondicaoPagamento, FormaRecebimentoPrazo, StatusPagamento, StatusParcela};
use App\Models\BaseModel;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Caixa\Models\BaixaPagamento;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\{AprovacaoDeDesconto, VendaEtapas, VendaProduto};
use App\Traits\{EmpresaTrait, RegistraAtividade};
use Illuminate\Database\Eloquent\{Collection, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany, HasManyThrough, HasOne};
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $rede_id
 * @property int $empresa_id
 * @property int|null $cliente_id
 * @property int|null $agendamento_id
 * @property int|null $venda_etapas_id
 * @property int|null $venda_produto_id
 * @property float $valor_total
 * @property float|null $valor_tabela Preco de tabela da venda; nulo = venda anterior a regra do desconto
 * @property int|null $vendedor_id Quem registrou a venda
 * @property float|null $limite_desconto_vendedor Limite de desconto de quem vendeu, na hora (nulo = sem limite)
 * @property-read Usuario|null $vendedor
 * @property-read AprovacaoDeDesconto|null $aprovacaoDeDesconto
 * @property float $desconto
 * @property float $acrescimo
 * @property CondicaoPagamento $condicao_pagamento
 * @property FormaRecebimentoPrazo|null $forma_recebimento_prazo
 * @property Carbon $mes_referencia
 * @property StatusPagamento $status
 * @property string|null $descricao
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Cliente|null $cliente
 * @property-read Agendamento|null $agendamento
 * @property-read VendaEtapas|null $vendaEtapas
 * @property-read VendaProduto|null $vendaProduto
 * @property-read Collection<int, ParcelaPagamento> $parcelas
 * @property-read Collection<int, BaixaPagamento> $baixas
 */
class Pagamento extends BaseModel
{
    use EmpresaTrait, RegistraAtividade, SoftDeletes;

    protected $table = 'pagamentos';

    protected $fillable = [
        'rede_id',
        'empresa_id',
        'cliente_id',
        'agendamento_id',
        'venda_etapas_id',
        'venda_produto_id',
        'valor_total',
        'valor_tabela',
        'vendedor_id',
        'limite_desconto_vendedor',
        'desconto',
        'acrescimo',
        'condicao_pagamento',
        'forma_recebimento_prazo',
        'mes_referencia',
        'status',
        'descricao',
    ];

    protected function casts(): array
    {
        return [
            'valor_total' => 'decimal:2',
            'valor_tabela' => 'decimal:2',
            'limite_desconto_vendedor' => 'decimal:2',
            'desconto' => 'decimal:2',
            'acrescimo' => 'decimal:2',
            'mes_referencia' => 'date',
            'condicao_pagamento' => CondicaoPagamento::class,
            'forma_recebimento_prazo' => FormaRecebimentoPrazo::class,
            'status' => StatusPagamento::class,
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    /**
     * Quem vendeu — inclusive quem ja saiu da equipe (usuario excluido): e quando o dono mais quer
     * saber quem deu o desconto.
     *
     * @return BelongsTo<Usuario, $this>
     */
    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'vendedor_id')->withTrashed();
    }

    /**
     * A aprovacao gasta nesta venda, quando o desconto passou do limite de quem vendeu (ADR-0040).
     *
     * @return HasOne<AprovacaoDeDesconto, $this>
     */
    public function aprovacaoDeDesconto(): HasOne
    {
        return $this->hasOne(AprovacaoDeDesconto::class, 'pagamento_id');
    }

    public function agendamento(): BelongsTo
    {
        return $this->belongsTo(Agendamento::class, 'agendamento_id');
    }

    public function vendaEtapas(): BelongsTo
    {
        return $this->belongsTo(VendaEtapas::class, 'venda_etapas_id');
    }

    public function vendaProduto(): BelongsTo
    {
        return $this->belongsTo(VendaProduto::class, 'venda_produto_id');
    }

    public function parcelas(): HasMany
    {
        return $this->hasMany(ParcelaPagamento::class, 'pagamento_id')->orderBy('numero');
    }

    public function baixas(): HasManyThrough
    {
        return $this->hasManyThrough(
            BaixaPagamento::class,
            ParcelaPagamento::class,
            'pagamento_id',
            'parcela_pagamento_id',
        );
    }

    // ███╗   ███╗███████╗████████╗██╗  ██╗ ██████╗ ██████╗ ███████╗
    // ████╗ ████║██╔════╝╚══██╔══╝██║  ██║██╔═══██╗██╔══██╗██╔════╝
    // ██╔████╔██║█████╗     ██║   ███████║██║   ██║██║  ██║███████╗
    // ██║╚██╔╝██║██╔══╝     ██║   ██╔══██║██║   ██║██║  ██║╚════██║
    // ██║ ╚═╝ ██║███████╗   ██║   ██║  ██║╚██████╔╝██████╔╝███████║
    // ╚═╝     ╚═╝╚══════╝   ╚═╝   ╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝

    /**
     * Desconto da venda em % da tabela (spec 2026-12-22, secao 12). `null` = titulo sem preco de
     * tabela (venda antiga ou conta avulsa): nao se sabe o desconto, e a tela nao mostra nada.
     */
    public function percentualDeDesconto(): ?float
    {
        if ($this->valor_tabela === null) {
            return null;
        }

        $tabela = (int) round((float) $this->valor_tabela * 100);
        $desconto = max(0, $tabela - (int) round((float) $this->valor_total * 100));

        return $tabela > 0 ? round($desconto * 100 / $tabela, 2) : 0.0;
    }

    /** Tem preco de tabela, e portanto desconto conhecido (venda feita depois da regra)? */
    public function temPrecoDeTabela(): bool
    {
        return $this->valor_tabela !== null;
    }

    /** Desconto em reais (0 sem desconto ou sem tabela). */
    public function valorDoDesconto(): float
    {
        return $this->valor_tabela === null ? 0.0 : max(0.0, round((float) $this->valor_tabela - (float) $this->valor_total, 2));
    }

    /** Acrescimo em reais: vendido acima da tabela (0 sem acrescimo ou sem tabela). */
    public function valorDoAcrescimo(): float
    {
        return $this->valor_tabela === null ? 0.0 : max(0.0, round((float) $this->valor_total - (float) $this->valor_tabela, 2));
    }

    /** Principal abatido das parcelas (base do saldo devedor). */
    public function valorPago(): float
    {
        return (float) $this->parcelas->sum('valor_pago');
    }

    /**
     * Total líquido que efetivamente entrou no caixa: valor principal + multa +
     * juros − desconto, somado das baixas NÃO estornadas.
     *
     * Baixa estornada nao conta: senao o detalhe da venda cancelada exibiria
     * "Recebido R$ 30,00" ao lado da mesma baixa riscada como "Estornado".
     * Mesma regra do extrato da conta (ContaController::extrato).
     */
    public function totalRecebidoLiquido(): float
    {
        $total = 0;
        foreach ($this->parcelas as $parcela) {
            foreach ($parcela->baixas as $baixa) {
                if ($baixa->estornado_em !== null) {
                    continue;
                }
                $total += $baixa->valorTotal();
            }
        }

        return (float) $total;
    }

    public function saldoRestante(): float
    {
        $ativo = $this->parcelas
            ->whereNotIn('status', [StatusParcela::Cancelado, StatusParcela::Renegociado])
            ->sum('valor');

        return (float) max($ativo - $this->valorPago(), 0);
    }

    public function proximaParcela(): ?ParcelaPagamento
    {
        return $this->parcelas
            ->where('status', StatusParcela::Pendente)
            ->sortBy('data_vencimento')
            ->first();
    }

    public function parcelasPagas(): int
    {
        return $this->parcelas->where('status', StatusParcela::Pago)->count();
    }

    public function parcelasTotalAtivo(): int
    {
        return $this->parcelas->whereNotIn('status', [StatusParcela::Cancelado])->count();
    }

    /**
     * Recalcula o status agregado do título a partir das parcelas e persiste.
     */
    public function recalcularStatus(): void
    {
        $parcelas = $this->parcelas()->get();
        if ($parcelas->isEmpty()) {
            return;
        }

        $ativas = $parcelas->reject(fn ($p) => $p->status === StatusParcela::Cancelado);

        if ($ativas->isEmpty()) {
            $this->update(['status' => StatusPagamento::Cancelado]);

            return;
        }

        $pagas = $ativas->filter(fn ($p) => $p->status === StatusParcela::Pago)->count();
        $pendentes = $ativas->count() - $pagas;

        if ($pagas === $ativas->count()) {
            $this->update(['status' => StatusPagamento::Pago]);
        } elseif ($pagas > 0) {
            $this->update(['status' => StatusPagamento::Parcial]);
        } else {
            $this->update(['status' => StatusPagamento::Pendente]);
        }
    }
}
