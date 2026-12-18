<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador\Descritores;

use App\Modules\Auditoria\Narrador\Descritor;
use Illuminate\Database\Eloquent\Model;

/** Registro sem descritor proprio (ou sem registro afetado): so o numero, campos humanizados. */
final class Generico extends Descritor
{
    /** @param class-string<Model>|null $classe */
    public function __construct(private readonly ?string $classe = null) {}

    public function modelo(): string
    {
        return $this->classe ?? Model::class;
    }

    public function entidade(): string
    {
        return 'o registro';
    }
}
