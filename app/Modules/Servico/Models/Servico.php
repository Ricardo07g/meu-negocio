<?php

declare(strict_types=1);

namespace App\Modules\Servico\Models;

use App\Enums\TipoServico;
use App\Models\BaseModel;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Arquivo\Contracts\PossuiArquivos;
use App\Modules\Venda\Models\VendaEtapas;
use App\Traits\{RegistraAtividade, TemArquivos};
use Illuminate\Database\Eloquent\{Collection, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $rede_id
 * @property string $nome
 * @property int $duracao
 * @property float $valor
 * @property TipoServico $tipo
 * @property int|null $qtd_etapas
 * @property string|null $descricao
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, Agendamento> $agendamentos
 * @property-read Collection<int, VendaEtapas> $vendasEtapas
 */
class Servico extends BaseModel implements PossuiArquivos
{
    use RegistraAtividade;
    use SoftDeletes;
    use TemArquivos;

    protected $table = 'servicos';

    protected $fillable = [
        'rede_id',
        'nome',
        'duracao',
        'valor',
        'tipo',
        'qtd_etapas',
        'descricao',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'tipo' => TipoServico::class,
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    public function agendamentos(): HasMany
    {
        return $this->hasMany(Agendamento::class, 'servico_id');
    }

    public function vendasEtapas(): HasMany
    {
        return $this->hasMany(VendaEtapas::class, 'servico_id');
    }

    // ███╗   ███╗███████╗████████╗██╗  ██╗ ██████╗ ██████╗ ███████╗
    // ████╗ ████║██╔════╝╚══██╔══╝██║  ██║██╔═══██╗██╔══██╗██╔════╝
    // ██╔████╔██║█████╗     ██║   ███████║██║   ██║██║  ██║███████╗
    // ██║╚██╔╝██║██╔══╝     ██║   ██╔══██║██║   ██║██║  ██║╚════██║
    // ██║ ╚═╝ ██║███████╗   ██║   ██║  ██║╚██████╔╝██████╔╝███████║
    // ╚═╝     ╚═╝╚══════╝   ╚═╝   ╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝

    public function isEtapas(): bool
    {
        return $this->tipo === TipoServico::Etapas;
    }

    public function isUnico(): bool
    {
        return $this->tipo === TipoServico::Unico;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function colecoesArquivo(): array
    {
        return [
            'avatar' => [
                'mimes' => ['jpg', 'jpeg', 'png', 'webp'],
                'max_kb' => 2048,
                'unica' => true,
                'thumb' => true,
            ],
        ];
    }
}
