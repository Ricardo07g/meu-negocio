<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Contratos;

/**
 * Detector que tem o proprio interruptor, separado do modo geral.
 *
 * O avaliador le o modo da chave devolvida: `desligado` nao roda o detector,
 * `observar` registra os motivos com peso zero e `ativo` aplica o peso.
 */
interface TemModoProprio
{
    /**
     * Chave da config (sem o prefixo `guarda-bot.`), ex.: `volume.modo`.
     */
    public function chaveDoModo(): string;
}
