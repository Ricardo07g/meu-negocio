<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Tenant\Models\Rede;

/** Liga o item "Confirmacao de identidade" da rede (ADR-0038) direto no banco, para os testes. */
trait LigaConfirmacao
{
    /** @param  list<ParteDaConfirmacao>|null  $partes  null = todas */
    protected function ligarConfirmacao(
        Rede $rede,
        ?array $partes = null,
        MetodoDeConfirmacao $metodo = MetodoDeConfirmacao::SenhaOuCodigo,
        int $minutos = 15,
    ): void {
        $partes ??= ParteDaConfirmacao::cases();
        $valores = [
            'confirmacao_ligada' => true,
            'confirmacao_metodo' => $metodo->value,
            'confirmacao_minutos' => $minutos,
        ];

        foreach (ParteDaConfirmacao::cases() as $parte) {
            $valores[$parte->coluna()] = in_array($parte, $partes, true);
        }

        $rede->forceFill($valores)->save();
    }
}
