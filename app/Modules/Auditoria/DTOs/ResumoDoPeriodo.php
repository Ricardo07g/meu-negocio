<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use Illuminate\Support\Collection;

/**
 * A coluna Resumo da auditoria: o escopo do periodo (periodo + unidade, sem pessoa, categoria,
 * modulo nem ponto). "Acoes" sao operacoes — o lote de uma requisicao conta uma vez.
 */
final readonly class ResumoDoPeriodo
{
    /**
     * `porPessoa`: quem agiu logado, de quem fez mais operacoes para quem fez menos (empate:
     * nome); `atencao` = operacoes da pessoa com algum ponto de atencao. `pontosPorTipo`:
     * operacoes por TipoPontoDeAtencao (valor => total), com todos os tipos.
     *
     * @param  Collection<int, array{id: int, nome: string, atividades: int, operacoes: int, atencao: int}>  $porPessoa
     * @param  array<string, int>  $pontosPorTipo
     */
    public function __construct(
        public Collection $porPessoa,
        public int $totalPontos,
        public array $pontosPorTipo,
    ) {}
}
