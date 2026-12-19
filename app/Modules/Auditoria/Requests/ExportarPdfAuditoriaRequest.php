<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\Models\Atividade;

/**
 * PDF do dia: o mesmo dia e os mesmos filtros da tela (o cursor nao muda o PDF, que traz o
 * dia inteiro ate o teto). Quem decide e o `exportar` da policy, nao o `viewAny`.
 */
class ExportarPdfAuditoriaRequest extends FiltrarAuditoriaRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('exportar', Atividade::class) ?? false;
    }
}
