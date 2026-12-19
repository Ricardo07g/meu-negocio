<?php

declare(strict_types=1);

namespace App\Support;

/**
 * O que a trilha de auditoria nao guarda. Duas listas, lidas por quem grava (trait
 * RegistraAtividade) e por quem mostra (o Narrador da Auditoria, mesmo diante de uma linha
 * antiga ou de um registro manual que as traga):
 *  - SEMPRE: colunas que nunca vao para a trilha — carimbos de tempo, segredos e estado
 *    tecnico de login (`logExcept`);
 *  - MASCARAR: dado pessoal cujo FATO importa ("alterou o CPF") mas cujo valor nao — vai para
 *    a trilha com o marcador VALOR_OCULTO no lugar do valor (vazio continua vazio).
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

    /**
     * Dado pessoal de clientes (CPF, nascimento) e texto livre (observacoes), em qualquer
     * model auditado.
     *
     * @var list<string>
     */
    public const MASCARAR = [
        'cpf',
        'data_nascimento',
        'observacoes',
        'observacao',
    ];

    /** O que a trilha guarda no lugar de um valor mascarado. */
    public const VALOR_OCULTO = '[oculto]';
}
