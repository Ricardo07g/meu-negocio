<?php

declare(strict_types=1);

namespace App\Modules\Conta\Services;

use App\Enums\{FormatoExportacao, StatusExportacao};
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Conta\Jobs\GerarExportacaoExtrato;
use App\Modules\Conta\Models\{Conta, Exportacao};
use Illuminate\Support\Carbon;

class ExportacaoService
{
    /**
     * Registra um pedido de exportacao (status processando) e enfileira o job que
     * gera a planilha. Tenancy explicita: rede_id/empresa_id vem da propria conta
     * (os traits preenchem so-se-vazio, entao os valores explicitos sao respeitados).
     */
    public function solicitar(Conta $conta, FormatoExportacao $formato, string $de, string $ate, int $usuarioId): Exportacao
    {
        $exportacao = Exportacao::create([
            'rede_id' => $conta->rede_id,
            'empresa_id' => $conta->empresa_id,
            'conta_id' => $conta->id,
            'usuario_id' => $usuarioId,
            'formato' => $formato,
            'periodo_inicio' => $de,
            'periodo_fim' => $ate,
            'status' => StatusExportacao::Processando,
        ]);

        $this->registrar($exportacao, $conta, DescricaoAtividade::ExportouExtrato);

        GerarExportacaoExtrato::dispatch($exportacao->id);

        return $exportacao;
    }

    /** Download do arquivo pronto, na trilha (log `exportacoes`). */
    public function registrarDownload(Exportacao $exportacao, Conta $conta): void
    {
        $this->registrar($exportacao, $conta, DescricaoAtividade::BaixouExtrato);
    }

    /** A descricao e a constante (quem le reconhece por ela); conta, periodo e formato vao nas propriedades. */
    private function registrar(Exportacao $exportacao, Conta $conta, DescricaoAtividade $acao): void
    {
        activity('exportacoes')
            ->performedOn($exportacao)
            ->causedBy(auth()->user())
            ->withProperties([
                'conta_id' => $conta->id,
                'periodo_inicio' => Carbon::parse($exportacao->periodo_inicio)->format('d/m/Y'),
                'periodo_fim' => Carbon::parse($exportacao->periodo_fim)->format('d/m/Y'),
                'formato' => $exportacao->formato->value,
            ])
            ->log($acao->value);
    }
}
