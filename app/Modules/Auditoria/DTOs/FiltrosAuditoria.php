<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria};
use Spatie\LaravelData\Data;

/**
 * Filtros do relatorio da auditoria (alem do dia). Vazio = sem filtro.
 *
 * `pessoa`: o que ela fez e os acessos sem login contra a conta dela (tentativas de entrada).
 *
 * `pessoa` e `unidade` chegam validados contra a rede pelo FiltrarAuditoriaRequest; o
 * service ainda filtra pela rede, entao um id de outra rede so devolve vazio.
 */
class FiltrosAuditoria extends Data
{
    public function __construct(
        public ?int $pessoa = null,
        public ?int $unidade = null,
        public ?CategoriaAuditoria $categoria = null,
        public ?ModuloAuditoria $modulo = null,
    ) {}
}
