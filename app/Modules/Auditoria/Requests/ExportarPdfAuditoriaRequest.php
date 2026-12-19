<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\Models\Atividade;
use Illuminate\Validation\Validator;

/**
 * PDF do dia: o mesmo dia e os mesmos filtros da tela (o cursor nao muda o PDF, que traz o
 * dia inteiro ate o teto). Quem decide e o `exportar` da policy, nao o `viewAny`.
 *
 * O periodo chega como na tela (`de`/`ate`, ou `dia`), mas precisa ser UM dia: um periodo
 * maior e recusado — nunca trocado em silencio pelo primeiro dia.
 */
class ExportarPdfAuditoriaRequest extends FiltrarAuditoriaRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('exportar', Atividade::class) ?? false;
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if ($validator->errors()->hasAny(['de', 'ate']) || ! $this->filled(['de', 'ate'])) {
                return;
            }

            if ((string) $this->input('de') !== (string) $this->input('ate')) {
                $validator->errors()->add('ate', 'O PDF é de um dia só — escolha um dia para gerá-lo.');
            }
        }];
    }
}
