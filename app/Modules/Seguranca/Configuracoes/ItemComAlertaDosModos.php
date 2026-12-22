<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

use App\Modules\Tenant\Models\Rede;

/**
 * Item com modos cuja troca tem um efeito colateral que precisa de destaque (o prazo do computador
 * autorizado cancela todas as autorizacoes). A tela mostra o aviso fixo sob as opcoes; a janela de
 * troca mostra o alerta em vermelho ANTES do efeito e usa o texto do botao.
 */
interface ItemComAlertaDosModos
{
    /** Aviso fixo sob as opcoes, com o item ligado (texto simples; null = sem aviso). */
    public function avisoDosModos(Rede $rede): ?string;

    /** O alerta da janela ao escolher este modo (null = sem alerta). */
    public function alertaDoModo(Rede $rede, string $modo): ?string;

    /** O texto do botao de confirmar da janela (null = "Confirmar"). */
    public function botaoDoModo(string $modo): ?string;
}
