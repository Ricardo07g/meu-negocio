<?php

declare(strict_types=1);

use App\Modules\Auditoria\Models\Atividade;

/*
 * Publicado de spatie/laravel-activitylog para apontar o model da trilha (Atividade, com
 * tenant e append-only) e a retencao da auditoria. O resto segue o padrao do pacote.
 */
return [

    /*
     * Com false, nenhuma atividade e gravada.
     */
    'enabled' => env('ACTIVITY_LOGGER_ENABLED', true),

    /*
     * A poda (`activitylog:clean`) apaga o que for mais velho que isto. Vem de
     * `config/auditoria.php` (AUDITORIA_RETENCAO_DIAS, com a guarda contra valor vazio):
     * os dois arquivos nao podem discordar.
     */
    'delete_records_older_than_days' => (require __DIR__.'/auditoria.php')['retencao_dias'],

    /*
     * Nome de log usado quando nenhum e informado ao helper activity().
     */
    'default_log_name' => 'default',

    /*
     * Driver de auth que resolve o causer padrao. Null = o guard padrao do Laravel.
     */
    'default_auth_driver' => null,

    /*
     * Com true, o subject devolve tambem models excluidos (soft delete).
     */
    'subject_returns_soft_deleted_models' => false,

    /*
     * Model da trilha. Precisa implementar Spatie\Activitylog\Contracts\Activity e estender
     * Illuminate\Database\Eloquent\Model.
     */
    'activity_model' => Atividade::class,

    /*
     * Tabela criada pelas migrations do pacote e usada pelo model.
     */
    'table_name' => env('ACTIVITY_LOGGER_TABLE_NAME', 'activity_log'),

    /*
     * Conexao da tabela. Sem valor, usa a database.default.
     */
    'database_connection' => env('ACTIVITY_LOGGER_DB_CONNECTION'),
];
