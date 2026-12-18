<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Colunas que NUNCA vao para a trilha de auditoria: carimbos de tempo, segredos e estado
 * tecnico de login. Uma lista so, lida por quem grava (trait RegistraAtividade, no
 * `logExcept`) e por quem mostra (o Narrador da Auditoria nunca as exibe, mesmo que uma
 * linha antiga ou um registro manual as traga).
 *
 * Mora numa classe, e nao no trait, porque constante de trait nao pode ser lida pelo nome do
 * trait. Nomes EXATOS: o `logExcept` do Spatie compara por igualdade, sem curinga.
 */
final class CamposForaDaTrilha
{
    /** @var list<string> */
    public const SEMPRE = [
        'created_at',
        'updated_at',
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_ultimo_passo',
    ];
}
