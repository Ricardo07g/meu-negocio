<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Unico lugar que escreve o aviso `guarda-bot: requisicao suspeita`, no canal
 * `log_canal`, para o POST publico e para a area logada.
 */
final class RegistroDeVeredito
{
    public function registrar(Request $request, Veredito $veredito, Modo $modo, string $acao): void
    {
        $canal = config('guarda-bot.log_canal');

        Log::channel(is_string($canal) && $canal !== '' ? $canal : null)->warning('guarda-bot: requisicao suspeita', [
            'modo' => $modo->value,
            'acao' => $acao,
            'score' => $veredito->score,
            // O que o score seria com as capacidades em observar ligadas: medir antes de ativar.
            'score_se_ativo' => $veredito->scoreSeAtivo,
            'motivos' => $veredito->motivos,
            'metodo' => $request->method(),
            // Nome da rota, ou o molde da URI: o valor de um parametro pode ser token.
            'rota' => Contexto::de($request)->rota,
            'ip' => $request->ip(),
        ]);
    }
}
