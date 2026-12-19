<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria, TipoPontoDeAtencao};
use Spatie\LaravelData\Data;

/**
 * Filtros do relatorio da auditoria (alem do dia). Vazio = sem filtro.
 *
 * `pessoa`: o que ela fez e os acessos sem login contra a conta dela (tentativas de entrada).
 *
 * `pessoa` e `unidade` chegam validados contra a rede pelo RecorteAuditoriaRequest; o
 * service ainda filtra pela rede, entao um id de outra rede so devolve vazio.
 */
class FiltrosAuditoria extends Data
{
    public function __construct(
        public ?int $pessoa = null,
        public ?int $unidade = null,
        public ?CategoriaAuditoria $categoria = null,
        public ?ModuloAuditoria $modulo = null,
        public ?TipoPontoDeAtencao $ponto = null,
        public bool $soAtencao = false,
    ) {}

    /**
     * Os filtros preenchidos como parametros de URL, na ordem do formulario — para os links
     * da tela (dia anterior/proximo, pessoa, exportar) levarem o recorte junto.
     *
     * @return array<string, int|string>
     */
    public function parametros(): array
    {
        return array_filter([
            'pessoa' => $this->pessoa,
            'unidade' => $this->unidade,
            'categoria' => $this->categoria?->value,
            'modulo' => $this->modulo?->value,
            'ponto' => $this->ponto?->value,
            'atencao' => $this->soAtencao ? 1 : null,
        ], fn (int|string|null $valor): bool => $valor !== null);
    }

    /** So a unidade: o recorte da coluna Resumo (periodo + unidade, sem os demais filtros). */
    public function escopo(): self
    {
        return new self(unidade: $this->unidade);
    }

    public function algum(): bool
    {
        return $this->parametros() !== [];
    }
}
