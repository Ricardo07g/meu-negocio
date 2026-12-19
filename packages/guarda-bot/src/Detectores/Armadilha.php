<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Detectores;

use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{Carimbo, Sinal};
use Ricardo07g\GuardaBot\Contratos\Detector;

/**
 * Honeypot + tempo minimo de preenchimento, renderizados pelo componente
 * <x-guarda-bot::armadilha />.
 *
 * - Campo invisivel preenchido: robo que preenche tudo o que encontra.
 * - Envio mais rapido que o minimo: script que posta assim que a pagina chega.
 *   Peso abaixo do limiar de proposito: gerenciador de senha tambem e rapido.
 * - Carimbo vencido ou de outra sessao: formulario velho ou reaproveitado.
 * - Campos ausentes: o POST nao veio do formulario renderizado.
 *
 * So avalia metodos que alteram estado; GET nunca carrega a armadilha.
 */
class Armadilha implements Detector
{
    public function __construct(private readonly Carimbo $carimbo) {}

    /**
     * Valor do campo de tempo (ver Carimbo): hora da renderizacao + vinculo com
     * a sessao, criptografados (o robo nao forja um formulario "antigo" nem
     * reaproveita o carimbo de outra sessao).
     */
    public function carimbo(?int $renderizadoEmMs = null, ?string $tokenDaSessao = null): string
    {
        return $this->carimbo->gerar($renderizadoEmMs, $tokenDaSessao);
    }

    public function avaliar(Request $request): array
    {
        if ($request->isMethodSafe()) {
            return [];
        }

        $campo = (string) config('guarda-bot.armadilha.campo');
        $campoTempo = (string) config('guarda-bot.armadilha.campo_tempo');

        if (! $request->exists($campo) && ! $request->exists($campoTempo)) {
            return [new Sinal('armadilha_ausente')];
        }

        $sinais = [];

        if (filled($request->input($campo))) {
            $sinais[] = new Sinal('armadilha_preenchida');
        }

        $leitura = $this->carimbo->ler($request->input($campoTempo), $request);

        if ($leitura === null) {
            $sinais[] = new Sinal('armadilha_invalida');

            return $sinais;
        }

        // No maximo um sinal de carimbo: aba velha de sessao expirada seria os
        // dois ao mesmo tempo e somaria acima do limiar.
        if (! $leitura->daMesmaSessao) {
            $sinais[] = new Sinal('carimbo_de_outra_sessao');
        } elseif ($leitura->vencido) {
            $sinais[] = new Sinal('carimbo_vencido');
        }

        if (now()->getTimestampMs() - $leitura->emitidoEmMs < (int) config('guarda-bot.armadilha.tempo_minimo_ms', 1500)) {
            $sinais[] = new Sinal('envio_rapido');
        }

        return $sinais;
    }
}
