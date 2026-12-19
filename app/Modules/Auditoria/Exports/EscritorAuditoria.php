<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Exports;

use App\Enums\FormatoExportacao;
use App\Modules\Auditoria\DTOs\{LinhaAuditoria, Mudanca};
use App\Modules\Auditoria\Support\Navegador;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\{Options as CsvOptions, Writer as CsvWriter};
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Escreve a planilha da auditoria (uma linha por atividade) em streaming: cada linha vai para
 * o destino assim que chega, e o destino do download e `php://output`. Mesmo estilo do
 * EscritorExtrato: CSV com `;` e BOM (o Excel pt-BR abre em colunas e com acentos).
 *
 * Toda celula e TEXTO. Nome, frase e detalhe trazem o que a equipe digitou — e quem e
 * auditado escolhe o proprio nome: no XLSX a celula e gravada como texto (nunca formula) e no
 * CSV o que o Excel leria como formula ganha um apostrofo na frente.
 */
final class EscritorAuditoria
{
    /** @var list<string> */
    public const CABECALHO = [
        'Data', 'Hora', 'Pessoa', 'Unidade', 'Categoria', 'Módulo', 'Frase', 'Mudanças', 'IP', 'Navegador', 'Requisição',
    ];

    /** O que o Excel trata como inicio de formula numa celula de CSV. */
    private const INICIO_DE_FORMULA = ['=', '+', '-', '@', "\t", "\r"];

    public function __construct(private readonly FormatoExportacao $formato) {}

    /**
     * Escreve ate `$limite` linhas; se houver mais, a ultima linha avisa o corte e o resto nem
     * e lido (a colecao preguicosa para de consultar).
     *
     * @param  iterable<LinhaAuditoria>  $linhas  uma por atividade, na ordem do arquivo
     * @return int linhas de atividade escritas
     */
    public function escrever(iterable $linhas, string $destino, int $limite): int
    {
        $writer = match ($this->formato) {
            FormatoExportacao::Csv => new CsvWriter(new CsvOptions(';', '"', true)),
            FormatoExportacao::Xlsx => new XlsxWriter,
        };
        $writer->openToFile($destino);
        $writer->addRow($this->linha(self::CABECALHO));

        $escritas = 0;
        foreach ($linhas as $linha) {
            if ($escritas >= $limite) {
                $writer->addRow($this->linha([
                    "Arquivo limitado a {$limite} linhas: o período tem mais atividades. Exporte um período menor ou use os filtros.",
                ]));
                break;
            }

            $writer->addRow($this->linha($this->colunas($linha)));
            $escritas++;
        }

        $writer->close();

        return $escritas;
    }

    /** @return list<string> as colunas do CABECALHO; vazio vira "—" */
    private function colunas(LinhaAuditoria $linha): array
    {
        return [
            $linha->momento->format('d/m/Y'),
            $linha->momento->format('H:i:s'),
            $linha->pessoa,
            $linha->unidade ?? '—',
            $linha->categoria?->label() ?? '—',
            $linha->modulo?->label() ?? '—',
            $linha->frase,
            $linha->mudancas !== [] ? implode('; ', array_map(fn (Mudanca $mudanca): string => self::mudanca($mudanca), $linha->mudancas)) : '—',
            $linha->ip ?? '—',
            Navegador::resumir($linha->navegador) ?? $linha->navegador ?? '—',
            $linha->requestId ?? '—',
        ];
    }

    /** "Telefone: 11999990000 → 11888880000"; na criacao so o valor novo ("Nome: Ana"). */
    private static function mudanca(Mudanca $mudanca): string
    {
        return $mudanca->antes === null
            ? "{$mudanca->campo}: ".($mudanca->depois ?? '—')
            : "{$mudanca->campo}: {$mudanca->antes} → ".($mudanca->depois ?? '—');
    }

    /** @param list<string> $valores */
    private function linha(array $valores): Row
    {
        return new Row(array_map(fn (string $valor): StringCell => new StringCell($this->protegido($valor)), $valores));
    }

    private function protegido(string $valor): string
    {
        if ($this->formato === FormatoExportacao::Csv && $valor !== '' && in_array($valor[0], self::INICIO_DE_FORMULA, true)) {
            return "'".$valor;
        }

        return $valor;
    }
}
