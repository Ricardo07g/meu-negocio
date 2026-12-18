<?php

declare(strict_types=1);

namespace App\Modules\Venda\Models;

use App\Modules\Produto\Models\Produto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Item de uma venda de produto.
 *
 * Invariante de tenancy: Model direto, sem `rede_id`/`empresa_id` nem escopo global. O
 * isolamento vem da venda dona do item: so e lido pela relacao `VendaProduto::itens()`
 * (escopada por rede e empresa) e so e criado pelo `CriarVendaProdutoAction`, para a venda
 * que ele acabou de criar. Nunca e resolvido por rota, route-model binding nem consulta
 * propria (`VendaProdutoItem::find/where`): se um dia precisar, ganha as colunas de tenant
 * e passa a estender `BaseModel` (com `EmpresaTrait`).
 *
 * @property int $id
 * @property int $venda_produto_id
 * @property int $produto_id
 * @property string $descricao
 * @property int $quantidade
 * @property float $valor_unitario
 * @property float $desconto
 * @property float $acrescimo
 * @property float $subtotal
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read VendaProduto $vendaProduto
 * @property-read Produto $produto
 */
class VendaProdutoItem extends Model
{
    protected $table = 'venda_produto_itens';

    protected $fillable = [
        'venda_produto_id',
        'produto_id',
        'descricao',
        'quantidade',
        'valor_unitario',
        'desconto',
        'acrescimo',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'valor_unitario' => 'decimal:2',
            'desconto' => 'decimal:2',
            'acrescimo' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    // ██████╗ ███████╗██╗      █████╗ ████████╗██╗ ██████╗ ███╗   ██╗███████╗
    // ██╔══██╗██╔════╝██║     ██╔══██╗╚══██╔══╝██║██╔═══██╗████╗  ██║██╔════╝
    // ██████╔╝█████╗  ██║     ███████║   ██║   ██║██║   ██║██╔██╗ ██║███████╗
    // ██╔══██╗██╔══╝  ██║     ██╔══██║   ██║   ██║██║   ██║██║╚██╗██║╚════██║
    // ██║  ██║███████╗███████╗██║  ██║   ██║   ██║╚██████╔╝██║ ╚████║███████║
    // ╚═╝  ╚═╝╚══════╝╚══════╝╚═╝  ╚═╝   ╚═╝   ╚═╝ ╚═════╝ ╚═╝  ╚═══╝╚══════╝

    public function vendaProduto(): BelongsTo
    {
        return $this->belongsTo(VendaProduto::class, 'venda_produto_id');
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class, 'produto_id');
    }
}
