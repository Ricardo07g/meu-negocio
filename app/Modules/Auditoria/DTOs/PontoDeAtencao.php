<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use App\Modules\Auditoria\Enums\TipoPontoDeAtencao;
use App\Modules\Auditoria\Models\Atividade;

/**
 * Uma operacao do dia que merece atencao. A operacao (lote) pode ter varias linhas — o
 * estorno de uma venda marca baixas, parcelas e o titulo —, mas vira um item so,
 * representado pela ultima linha gravada (o registro que o usuario acionou, depois das
 * cascatas) e com todos os tipos que ela tocou.
 */
final readonly class PontoDeAtencao
{
    /** @param list<TipoPontoDeAtencao> $tipos na ordem do enum */
    public function __construct(
        public Atividade $atividade,
        public array $tipos,
    ) {}
}
