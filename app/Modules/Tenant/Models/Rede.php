<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Models;

use App\Enums\StatusRede;
use App\Modules\Seguranca\Enums\ModoExportacao;
use App\Modules\Usuario\Models\Usuario;
use App\Traits\{RegistraAtividade, ResolveIdNumericoNaRota};
use Illuminate\Database\Eloquent\{Collection, Model, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Tenant raiz. Agrupa as licencas do mesmo dono — o plano mora em cada `Empresa`,
 * nao aqui: a rede nao e a unidade comercial.
 *
 * @property int $id
 * @property string $nome
 * @property StatusRede $status
 * @property bool $exigir_2fa
 * @property bool $exigir_2fa_exportar
 * @property ModoExportacao $exigir_2fa_exportar_modo
 * @property bool $troca_senha_periodica
 * @property int $troca_senha_dias
 * @property Carbon|null $troca_senha_desde
 * @property Carbon|null $troca_senha_pedida_em
 * @property Carbon|null $troca_senha_vale_a_partir
 * @property bool $computador_autorizado
 * @property int $computador_autorizado_meses
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, Empresa> $empresas
 * @property-read Collection<int, Usuario> $usuarios
 */
class Rede extends Model
{
    use RegistraAtividade;
    use ResolveIdNumericoNaRota;
    use SoftDeletes;

    protected $table = 'redes';

    protected $fillable = [
        'nome',
        'status',
    ];

    /**
     * Fora da trilha de alteracoes: as datas da troca de senha sao consequencia de ligar o item,
     * mudar o periodo ou pedir a troca — e cada um desses ja tem linha propria no log `acessos`.
     *
     * @var list<string>
     */
    // Cada acao destes itens ja tem linha propria na trilha (RedePassouAExigir..., PeriodoDa...).
    protected array $atividadeIgnorar = [
        'troca_senha_desde', 'troca_senha_pedida_em', 'troca_senha_vale_a_partir',
        'computador_autorizado', 'computador_autorizado_meses',
    ];

    /**
     * O padrao da coluna tambem na instancia nova (antes de reler o banco): sem ele o modo da
     * exportacao seria null ate o `refresh()`. Fora do $fillable de proposito, como as exigencias.
     */
    protected $attributes = [
        'exigir_2fa_exportar_modo' => ModoExportacao::Janela->value,
        'troca_senha_periodica' => false,
        'troca_senha_dias' => 45,
        'computador_autorizado' => false,
        'computador_autorizado_meses' => 3,
    ];

    protected function casts(): array
    {
        return [
            'status' => StatusRede::class,
            'exigir_2fa' => 'boolean',
            'exigir_2fa_exportar' => 'boolean',
            'exigir_2fa_exportar_modo' => ModoExportacao::class,
            'troca_senha_periodica' => 'boolean',
            'troca_senha_dias' => 'integer',
            'troca_senha_desde' => 'datetime',
            'troca_senha_pedida_em' => 'datetime',
            'troca_senha_vale_a_partir' => 'datetime',
            'computador_autorizado' => 'boolean',
            'computador_autorizado_meses' => 'integer',
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    /** @return HasMany<Empresa, $this> */
    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class, 'rede_id');
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(Usuario::class, 'rede_id');
    }
}
