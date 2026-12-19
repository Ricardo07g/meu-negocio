<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Services;

use App\Enums\FormatoExportacao;
use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, LinhaAuditoria};
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Exports\EscritorAuditoria;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\CarbonImmutable;
use Illuminate\Support\{LazyCollection, Str};

/**
 * Exportacao da auditoria: a planilha (CSV/XLSX) de um periodo e o PDF do dia.
 *
 * Sem tabela, fila ou arquivo guardado: a planilha e escrita direto na resposta (streaming,
 * em pedacos, memoria constante) e o PDF e gerado na hora. A rede vai SEMPRE explicita na
 * leitura (o escopo do model nao filtra sem usuario logado). Toda exportacao aceita fica na
 * propria trilha, no log `exportacoes` — a auditoria da auditoria.
 */
class ExportacaoAuditoriaService
{
    /** Atividades lidas e narradas por vez (uma consulta por pedaco, nunca por linha). */
    public const PEDACO = 500;

    /** Formato gravado na trilha para o PDF do dia (a planilha usa FormatoExportacao). */
    public const FORMATO_PDF = 'pdf';

    public function __construct(
        private readonly AuditoriaService $auditoria,
        private readonly Narrador $narrador,
    ) {}

    /**
     * Escreve a planilha do periodo em `$destino` (`php://output` no download), ate o teto
     * `auditoria.exportacao_max_linhas`.
     *
     * @return int linhas de atividade escritas
     */
    public function escreverPlanilha(int $redeId, string $de, string $ate, FiltrosAuditoria $filtros, FormatoExportacao $formato, string $destino): int
    {
        return (new EscritorAuditoria($formato))->escrever(
            $this->linhasDoPeriodo($redeId, $de, $ate, $filtros),
            $destino,
            (int) config('auditoria.exportacao_max_linhas'),
        );
    }

    /**
     * Uma linha por ATIVIDADE, em ordem cronologica: o lote que a tela agrupa vira linhas
     * proprias. Lida e narrada em pedacos de PEDACO, sob demanda (quem percorre para no teto).
     *
     * @return LazyCollection<int, LinhaAuditoria>
     */
    public function linhasDoPeriodo(int $redeId, string $de, string $ate, FiltrosAuditoria $filtros): LazyCollection
    {
        return $this->auditoria->doPeriodo($redeId, $de, $ate, $filtros, self::PEDACO)
            ->chunk(self::PEDACO)
            ->flatMap(fn (LazyCollection $pedaco): array => $this->umaPorAtividade($pedaco->values()->all(), $redeId));
    }

    /**
     * O que a view `auditoria::pdf` precisa: cabecalho (rede, recorte, dia, quem gerou e
     * quando), resumo, pontos de atencao e a linha do tempo — as `auditoria.pdf_max_linhas`
     * atividades mais recentes, agrupadas por operacao como na tela.
     *
     * @return array<string, mixed>
     */
    public function pdfDoDia(Usuario $quem, string $dia, FiltrosAuditoria $filtros): array
    {
        $redeId = (int) $quem->rede_id;
        $limite = (int) config('auditoria.pdf_max_linhas');
        $resumo = $this->auditoria->resumoDoDia($redeId, $dia, $filtros);
        ['pessoas' => $pessoas, 'unidades' => $unidades] = $this->auditoria->opcoesDosFiltros($redeId);

        return [
            'rede' => Rede::query()->findOrFail($redeId),
            'dia' => $dia,
            'filtros' => $filtros,
            'pessoa' => $filtros->pessoa !== null ? $pessoas->firstWhere('id', $filtros->pessoa)?->nome : null,
            'unidade' => $filtros->unidade !== null ? $unidades->firstWhere('id', $filtros->unidade)?->nome : null,
            'variasUnidades' => $unidades->count() > 1,
            'geradoPor' => (string) $quem->nome,
            'geradoEm' => CarbonImmutable::now((string) config('auditoria.fuso')),
            'resumo' => $resumo,
            'pontos' => $this->narrador->narrarPontos($resumo->pontos, $redeId),
            'linhas' => $this->narrador->narrarEmPedacos(
                $this->auditoria->ultimasDoDia($redeId, $dia, $filtros, $limite),
                $redeId,
                self::PEDACO,
            ),
            'limite' => $limite,
            'cortado' => $resumo->atividades > $limite,
        ];
    }

    /** `auditoria-<rede>-<datas>.<extensao>`: "auditoria-studio-bela-vista-2026-12-01-2026-12-05.csv". */
    public function nomeDoArquivo(Rede $rede, string $extensao, string ...$datas): string
    {
        return implode('-', ['auditoria', Str::slug((string) $rede->nome) ?: 'rede', ...$datas]).'.'.$extensao;
    }

    public function registrarPlanilha(Usuario $quem, string $de, string $ate, FormatoExportacao $formato, FiltrosAuditoria $filtros): void
    {
        $this->registrar($quem, $de, $ate, $formato->value, $filtros);
    }

    public function registrarPdf(Usuario $quem, string $dia, FiltrosAuditoria $filtros): void
    {
        $this->registrar($quem, $dia, $dia, self::FORMATO_PDF, $filtros);
    }

    /**
     * A descricao e a constante (quem le reconhece por ela); periodo, formato e filtros vao nas
     * propriedades. Sem registro afetado: a rede vem de quem exportou.
     */
    private function registrar(Usuario $quem, string $de, string $ate, string $formato, FiltrosAuditoria $filtros): void
    {
        activity('exportacoes')
            ->causedBy($quem)
            ->withProperties([
                'de' => $de,
                'ate' => $ate,
                'formato' => $formato,
                'filtros' => $filtros->parametros(),
            ])
            ->log(DescricaoAtividade::ExportouAuditoria->value);
    }

    /**
     * Narra um pedaco (em lote) e devolve cada atividade como uma linha, na ordem do pedaco:
     * a principal de cada operacao e os sub-itens, achatados.
     *
     * @param  list<Atividade>  $atividades
     * @return list<LinhaAuditoria>
     */
    private function umaPorAtividade(array $atividades, int $redeId): array
    {
        $posicao = array_flip(array_map(fn (Atividade $atividade): int => (int) $atividade->id, $atividades));

        return $this->narrador->narrar($atividades, $redeId, juntar: false)
            ->flatMap(fn (LinhaAuditoria $linha): array => [$linha, ...$linha->subItens])
            ->sortBy(fn (LinhaAuditoria $linha): int => $posicao[$linha->id])
            ->values()
            ->all();
    }
}
