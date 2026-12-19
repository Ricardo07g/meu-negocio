<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use Illuminate\Support\Collection;

/**
 * Resumo do dia da auditoria (ja com os filtros aplicados).
 *
 * "Atividades" sao linhas da trilha; "operacoes" sao o que o usuario fez — as linhas de um
 * mesmo lote (uma requisicao de escrita) contam uma vez. Pontos de atencao contam operacoes.
 */
final readonly class ResumoDoDia
{
    /**
     * `porPessoa`: quem agiu logado, de quem mais fez para quem menos fez. `pontosPorTipo`:
     * operacoes por TipoPontoDeAtencao (valor => total), com todos os tipos. `pontos`: a
     * lista curta, mais recentes primeiro.
     *
     * @param  Collection<int, array{id: int, nome: string, atividades: int, operacoes: int, atencao: int}>  $porPessoa
     * @param  array<string, int>  $pontosPorTipo
     * @param  Collection<int, PontoDeAtencao>  $pontos
     */
    public function __construct(
        public int $atividades,
        public int $operacoes,
        public Collection $porPessoa,
        public int $totalPontos,
        public array $pontosPorTipo,
        public Collection $pontos,
    ) {}
}
