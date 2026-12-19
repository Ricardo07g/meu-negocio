<?php

declare(strict_types=1);

namespace App\Support\Banco;

use RuntimeException;

/**
 * Recusa do importador com mensagem escrita por ele: diz tabela, id e coluna, nunca o
 * conteudo da linha. E a unica excecao cuja mensagem o comando imprime; qualquer outra
 * (inclusive as do banco, que trazem o SQL com os valores) sai so com classe e tabela.
 */
final class ImportacaoRecusada extends RuntimeException {}
