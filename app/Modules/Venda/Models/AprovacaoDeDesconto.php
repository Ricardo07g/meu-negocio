<?php

declare(strict_types=1);

namespace App\Modules\Venda\Models;

use App\Enums\SituacaoAprovacaoDesconto;
use App\Models\BaseModel;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Percentual;
use App\Support\Venda\CalculoDoDesconto;
use App\Traits\EmpresaTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pedido de aprovacao de um desconto acima do limite do vendedor (ADR-0040). Quem grava e o service
 * `AprovacoesDeDesconto`: nada aqui entra por mass-assignment, e toda mudanca de situacao e um UPDATE
 * condicional (nunca `save()` de um model lido antes). Sem `RegistraAtividade`: cada passo tem linha
 * propria na trilha.
 *
 * @property int $id
 * @property int $rede_id
 * @property int $empresa_id
 * @property int $solicitante_id
 * @property int|null $aprovador_id
 * @property int|null $pagamento_id
 * @property string $tipo
 * @property array<string, mixed> $foto
 * @property string $impressao
 * @property array<string, mixed>|null $formulario
 * @property string $valor_tabela
 * @property string $valor_cobrado
 * @property string $percentual
 * @property string $limite_solicitante
 * @property string $motivo
 * @property string|null $motivo_recusa
 * @property SituacaoAprovacaoDesconto $situacao
 * @property Carbon $pedido_em
 * @property Carbon $expira_em
 * @property Carbon|null $decidido_em
 * @property Carbon|null $usado_em
 * @property-read Usuario|null $solicitante
 * @property-read Usuario|null $aprovador
 * @property-read Pagamento|null $pagamento
 * @property-read Empresa|null $empresa
 */
class AprovacaoDeDesconto extends BaseModel
{
    use EmpresaTrait;

    protected $table = 'aprovacoes_desconto';

    protected $fillable = [];

    protected $hidden = [
        'formulario',
        'impressao',
    ];

    protected function casts(): array
    {
        return [
            'situacao' => SituacaoAprovacaoDesconto::class,
            'foto' => 'array',
            'formulario' => 'array',
            'valor_tabela' => 'decimal:2',
            'valor_cobrado' => 'decimal:2',
            'percentual' => 'decimal:2',
            'limite_solicitante' => 'decimal:2',
            'pedido_em' => 'datetime',
            'expira_em' => 'datetime',
            'decidido_em' => 'datetime',
            'usado_em' => 'datetime',
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    /** Com os excluidos: o historico continua dizendo quem pediu. @return BelongsTo<Usuario, $this> */
    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'solicitante_id')->withTrashed();
    }

    /** @return BelongsTo<Usuario, $this> */
    public function aprovador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'aprovador_id')->withTrashed();
    }

    /** @return BelongsTo<Pagamento, $this> */
    public function pagamento(): BelongsTo
    {
        return $this->belongsTo(Pagamento::class, 'pagamento_id');
    }

    // ███████╗███████╗████████╗ █████╗ ██████╗  ██████╗
    // ██╔════╝██╔════╝╚══██╔══╝██╔══██╗██╔══██╗██╔═══██╗
    // █████╗  ███████╗   ██║   ███████║██║  ██║██║   ██║
    // ██╔══╝  ╚════██║   ██║   ██╔══██║██║  ██║██║   ██║
    // ███████╗███████║   ██║   ██║  ██║██████╔╝╚██████╔╝
    // ╚══════╝╚══════╝   ╚═╝   ╚═╝  ╚═╝╚═════╝  ╚═════╝

    /** Pendente ou aprovado, e dentro do prazo (o vencimento e calculado na leitura, sem agendador). */
    public function viva(): bool
    {
        return $this->situacao->viva() && $this->expira_em->isFuture();
    }

    /** Quem pediu ainda entra no sistema? Inativo, suspenso ou excluido nao salvaria a venda. */
    public function solicitantePodeVender(): bool
    {
        $quem = $this->solicitante;

        return $quem !== null && $quem->ativo && ! $quem->estaSuspenso() && ! $quem->trashed();
    }

    public function segundosRestantes(): int
    {
        return $this->viva() ? max(0, (int) ceil(now()->diffInSeconds($this->expira_em))) : 0;
    }

    /**
     * O desconto cabe no teto (%) de quem decide? `null` = sem teto. A conta e a mesma do limite do
     * vendedor, em centavos: 10,0033% aparece como "10%" na tela e nao cabe em 10%.
     */
    public function cabeNoTeto(?float $teto): bool
    {
        if ($teto === null) {
            return true;
        }

        return $teto > 0 && ! $this->calculo()->excede($teto);
    }

    /** Quem decidiu, ao lado da situacao no historico: cancelar e vencer nao foram obra de quem aprovou. */
    public function fraseDeQuemDecidiu(): string
    {
        $por = 'por '.($this->aprovador->nome ?? 'pessoa excluída');

        return match ($this->situacao) {
            SituacaoAprovacaoDesconto::Aprovado, SituacaoAprovacaoDesconto::Recusado, SituacaoAprovacaoDesconto::Pendente => $por,
            SituacaoAprovacaoDesconto::Usado => "aprovado {$por}",
            SituacaoAprovacaoDesconto::Cancelado, SituacaoAprovacaoDesconto::Vencido => "tinha sido aprovado {$por}",
        };
    }

    /** "8,7%", como na tela de venda. */
    public function percentualTexto(): string
    {
        return Percentual::texto((float) $this->percentual);
    }

    public function valorDoDesconto(): float
    {
        return round((float) $this->valor_tabela - (float) $this->valor_cobrado, 2);
    }

    private function calculo(): CalculoDoDesconto
    {
        return CalculoDoDesconto::deLinhasEmCentavos([[
            'tabela' => (int) round((float) $this->valor_tabela * 100),
            'cobrado' => (int) round((float) $this->valor_cobrado * 100),
        ]]);
    }

    /**
     * O que a tela de quem vende precisa saber do pedido (ao abrir e a cada consulta).
     *
     * @return array{id: int, situacao: string, aprovador: string|null, motivo_recusa: string|null, segundos_restantes: int}
     */
    public function resumoParaQuemPediu(): array
    {
        return [
            'id' => $this->id,
            'situacao' => $this->situacao->value,
            'aprovador' => $this->aprovador?->nome,
            'motivo_recusa' => $this->motivo_recusa,
            'segundos_restantes' => $this->segundosRestantes(),
        ];
    }
}
