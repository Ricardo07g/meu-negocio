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

    /* Teto de um periodo na tela do relatorio, em dias (contando o primeiro e o ultimo). */
    'tela_max_dias' => 31,

    /* Teto de um periodo exportado (CSV/XLSX), em dias e em linhas. */
    'exportacao_max_dias' => 31,
    'exportacao_max_linhas' => 20000,

    /*
     * Teto de atividades do PDF do dia (as mais recentes). O dompdf monta o documento inteiro
     * na memoria: 90 e o que cabe com folga no limite padrao do PHP (128 MB), no pior caso
     * medido — cadastro de cliente com todos os campos, IP e navegador, ~90 MB de pico. O dia
     * inteiro vai pela planilha.
     */
    'pdf_max_linhas' => 90,

];
