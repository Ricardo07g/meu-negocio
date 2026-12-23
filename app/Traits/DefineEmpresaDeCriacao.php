<?php

declare(strict_types=1);

namespace App\Traits;

use Closure;

/**
 * Define a empresa de criacao (ME-010) ao redor de uma operacao de escrita.
 *
 * Centraliza o contrato da chave de sessao `empresa_criacao_atual`, usada pelo
 * `EmpresaTrait::creating` para garantir que toda a cascata de um registro
 * transacional (ex.: Venda -> Pagamento -> Parcela -> Baixa -> Lancamento)
 * herde a mesma empresa, mesmo quando ha varias selecionadas no header ou o
 * usuario chegou via link direto sem passar pela listagem.
 *
 * O `finally` garante que a chave seja sempre limpa apos a operacao, evitando
 * que o override vaze para requests seguintes.
 */
trait DefineEmpresaDeCriacao
{
    /**
     * Executa o callback com a empresa de criacao fixada na sessao.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function comEmpresaDeCriacao(?int $empresaId, Closure $callback): mixed
    {
        if ($empresaId !== null) {
            session(['empresa_criacao_atual' => $empresaId]);
        }

        try {
            return $callback();
        } finally {
            session()->forget('empresa_criacao_atual');
        }
    }

    /**
     * Como `comEmpresaDeCriacao`, e a unidade tambem vira o contexto (`empresa_contexto_atual`) enquanto
     * dura a operacao. O EmpresaTrait le o contexto antes de tudo: com o filtro da listagem em outra
     * unidade (basta outra aba), o que e da unidade certa responderia 404 e o que nasce iria para a
     * errada. No fim, o filtro da pessoa volta como estava.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function naUnidade(int $empresaId, Closure $callback): mixed
    {
        $acessiveis = session('empresas_atuais');

        // Defesa em profundidade: so uma unidade que a pessoa acessa vira contexto.
        if (is_array($acessiveis) && ! in_array($empresaId, array_map('intval', $acessiveis), true)) {
            return $this->comEmpresaDeCriacao($empresaId, $callback);
        }

        $filtro = session('empresa_contexto_atual');
        session(['empresa_contexto_atual' => $empresaId]);

        try {
            return $this->comEmpresaDeCriacao($empresaId, $callback);
        } finally {
            $filtro === null ? session()->forget('empresa_contexto_atual') : session(['empresa_contexto_atual' => $filtro]);
        }
    }
}
