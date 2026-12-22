<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/**
 * Por que a pessoa precisa criar uma senha nova agora (spec troca de senha, 8.2). O valor vai para
 * a trilha (`properties.motivo` da troca); o rotulo, para o relatorio do Admin.
 */
enum MotivoTrocaDeSenha: string
{
    case Periodica = 'periodica';
    case PedidoDoAdmin = 'pedido_do_admin';

    public function rotulo(): string
    {
        return match ($this) {
            self::Periodica => 'Troca periódica',
            self::PedidoDoAdmin => 'Pedido do administrador',
        };
    }
}
