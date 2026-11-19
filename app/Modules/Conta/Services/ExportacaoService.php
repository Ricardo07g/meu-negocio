<?php

declare(strict_types=1);

namespace App\Modules\Conta\Services;

use App\Enums\{FormatoExportacao, StatusExportacao};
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

        $this->registrar($exportacao, $conta, 'Exportou');

        GerarExportacaoExtrato::dispatch($exportacao->id);

        return $exportacao;
    }

    /** Download do arquivo pronto, na trilha (log `exportacoes`). */
    public function registrarDownload(Exportacao $exportacao, Conta $conta): void
    {
        $this->registrar($exportacao, $conta, 'Baixou');
    }

    private function registrar(Exportacao $exportacao, Conta $conta, string $verbo): void
    {
        $formato = $exportacao->formato instanceof FormatoExportacao ? $exportacao->formato : FormatoExportacao::from((string) $exportacao->formato);
        $de = Carbon::parse($exportacao->periodo_inicio)->format('d/m/Y');
        $ate = Carbon::parse($exportacao->periodo_fim)->format('d/m/Y');

        activity('exportacoes')
            ->performedOn($exportacao)
            ->causedBy(auth()->user())
            ->withProperties(['conta_id' => $conta->id, 'periodo_inicio' => $de, 'periodo_fim' => $ate, 'formato' => $formato->value])
            ->log("{$verbo} o extrato de {$conta->nome} de {$de} a {$ate} em {$formato->label()}");
    }
}
