<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Models;

use App\Models\BaseModel;
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Autorizacao de uma pessoa num navegador (ADR-0037). O navegador e o "cracha" do cookie
 * `mn_computador`; aqui so o hash dele. Quem grava e o service `ComputadorAutorizado` (situacao,
 * hashes e datas ficam fora do $fillable de proposito: politica de seguranca nao entra por
 * mass-assignment). Sem `RegistraAtividade`: cada decisao tem linha propria na trilha.
 *
 * @property int $id
 * @property int $rede_id
 * @property int $usuario_id
 * @property string $computador_hash
 * @property string|null $nome
 * @property string $navegador
 * @property SituacaoDaAutorizacao $situacao
 * @property Carbon $pedida_em
 * @property Carbon|null $decidida_em
 * @property int|null $decidida_por_id
 * @property FormaDeAprovacao|null $forma
 * @property Carbon|null $expira_em
 * @property Carbon|null $encerrada_em
 * @property MotivoDoEncerramento|null $motivo_encerramento
 * @property int|null $encerrada_por_id
 * @property string|null $link_hash
 * @property Carbon|null $link_expira_em
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Usuario|null $usuario
 * @property-read Usuario|null $decididaPor
 * @property-read Usuario|null $encerradaPor
 */
class AutorizacaoDeComputador extends BaseModel
{
    protected $table = 'autorizacoes_computador';

    protected $fillable = [
        'nome',
        'navegador',
    ];

    protected $hidden = [
        'computador_hash',
        'link_hash',
    ];

    protected function casts(): array
    {
        return [
            'situacao' => SituacaoDaAutorizacao::class,
            'forma' => FormaDeAprovacao::class,
            'motivo_encerramento' => MotivoDoEncerramento::class,
            'pedida_em' => 'datetime',
            'decidida_em' => 'datetime',
            'expira_em' => 'datetime',
            'encerrada_em' => 'datetime',
            'link_expira_em' => 'datetime',
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    /** @return BelongsTo<Usuario, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    /** @return BelongsTo<Usuario, $this> */
    public function decididaPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'decidida_por_id');
    }

    /** @return BelongsTo<Usuario, $this> */
    public function encerradaPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'encerrada_por_id');
    }

    // ███████╗ ██████╗ ██████╗ ██████╗ ███████╗███████╗
    // ██╔════╝██╔════╝██╔═══██╗██╔══██╗██╔════╝██╔════╝
    // ███████╗██║     ██║   ██║██████╔╝█████╗  ███████╗
    // ╚════██║██║     ██║   ██║██╔═══╝ ██╔══╝  ╚════██║
    // ███████║╚██████╗╚██████╔╝██║     ███████╗███████║
    // ╚══════╝ ╚═════╝ ╚═════╝ ╚═╝     ╚══════╝╚══════╝

    /** Pendentes e aprovadas: no maximo uma por pessoa + navegador. */
    public function scopeVivas(Builder $query): Builder
    {
        return $query->whereIn('situacao', [SituacaoDaAutorizacao::Pendente->value, SituacaoDaAutorizacao::Aprovada->value]);
    }

    // ███████╗███████╗████████╗ █████╗ ██████╗  ██████╗
    // ██╔════╝██╔════╝╚══██╔══╝██╔══██╗██╔══██╗██╔═══██╗
    // █████╗  ███████╗   ██║   ███████║██║  ██║██║   ██║
    // ██╔══╝  ╚════██║   ██║   ██╔══██║██║  ██║██║   ██║
    // ███████╗███████║   ██║   ██║  ██║██████╔╝╚██████╔╝
    // ╚══════╝╚══════╝   ╚═╝   ╚═╝  ╚═╝╚═════╝  ╚═════╝

    /** Aprovada e dentro do prazo: e isto que a barreira confere. */
    public function estaValida(): bool
    {
        return $this->situacao === SituacaoDaAutorizacao::Aprovada
            && $this->expira_em !== null
            && $this->expira_em->isFuture();
    }

    /** Aprovada, mas com o prazo vencido. */
    public function estaVencida(): bool
    {
        return $this->situacao === SituacaoDaAutorizacao::Aprovada
            && $this->expira_em !== null
            && ! $this->expira_em->isFuture();
    }
}
