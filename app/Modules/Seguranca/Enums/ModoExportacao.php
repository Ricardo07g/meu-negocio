<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Enums;

/** Como o codigo do app e pedido para exportar (`redes.exigir_2fa_exportar_modo`). */
enum ModoExportacao: string
{
    case Janela = 'janela';
    case CadaDownload = 'cada_download';

    public function rotulo(): string
    {
        return match ($this) {
            self::Janela => 'Uma vez a cada 15 minutos',
            self::CadaDownload => 'A cada download',
        };
    }
}
