<?php

declare(strict_types=1);

return [

    /*
     * Quantos dias a trilha de auditoria fica guardada — a MESMA para todos os planos.
     * `config/activitylog.php` le este valor para a poda (`activitylog:clean`): uma fonte so.
     * Vazio, zero, negativo ou invalido cai no padrao: virar "0 dias" faria a poda apagar a
     * trilha inteira.
     */
    'retencao_dias' => max(0, (int) env('AUDITORIA_RETENCAO_DIAS', 365)) ?: 365,

    /*
     * Fuso do "dia" do relatorio. O app roda em UTC (config/app.php); o dia que o dono da rede
     * consulta e o dele — mesmo motivo do `ia.fuso`.
     */
    'fuso' => env('AUDITORIA_FUSO', 'America/Sao_Paulo'),

    /* Teto de um periodo exportado (CSV/XLSX), em dias e em linhas. */
    'exportacao_max_dias' => 31,
    'exportacao_max_linhas' => 20000,

    /* Teto de linhas do PDF do dia. */
    'pdf_max_linhas' => 2000,

];
