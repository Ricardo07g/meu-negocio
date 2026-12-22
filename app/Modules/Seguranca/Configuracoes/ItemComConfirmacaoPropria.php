<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

/**
 * Item que diz com as proprias palavras o que aconteceu ao ligar ou desligar. A frase generica
 * ("<nome> ativada") concorda com nomes femininos ("Troca de senha periodica"); um nome masculino
 * ("Acesso so por computador autorizado") ou um efeito que a pessoa precisa saber na hora pede a sua.
 */
interface ItemComConfirmacaoPropria
{
    /** Sem ponto final de "Registrado na auditoria." — o controller acrescenta quando gravou. */
    public function confirmacaoAoDefinir(bool $ativo, bool $mudou): string;
}
