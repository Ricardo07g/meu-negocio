<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Support;

use Illuminate\Support\Str;

/**
 * Le o User-Agent gravado na trilha e devolve o que o dono entende: "Chrome no Windows",
 * "Safari no iPhone". Parse simples por marcadores conhecidos, sem dependencia nova — a
 * tela mostra o texto completo ao passar o mouse, para quem precisar do detalhe.
 *
 * A ordem dos marcadores e a regra: navegadores se fantasiam uns dos outros (o Edge e o
 * Opera dizem que sao Chrome, o Chrome diz que e Safari) e sistemas tambem (Android e
 * ChromeOS dizem Linux, iPhone e iPad dizem Mac OS X). O primeiro marcador que bater vence.
 */
final class Navegador
{
    private const TAMANHO_MAXIMO = 40;

    /** @var array<string, string> marcador => nome */
    private const NAVEGADORES = [
        'Edg/' => 'Edge',
        'EdgA/' => 'Edge',
        'EdgiOS/' => 'Edge',
        'Edge/' => 'Edge',
        'OPR/' => 'Opera',
        'Opera' => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/' => 'Firefox',
        'FxiOS/' => 'Firefox',
        'CriOS/' => 'Chrome',
        'Chrome/' => 'Chrome',
        'Chromium/' => 'Chromium',
        'Safari/' => 'Safari',
    ];

    /** @var array<string, string> marcador => nome */
    private const SISTEMAS = [
        'Windows' => 'Windows',
        'Android' => 'Android',
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'CrOS' => 'ChromeOS',
        'Macintosh' => 'macOS',
        'Mac OS X' => 'macOS',
        'Linux' => 'Linux',
    ];

    public static function resumir(?string $userAgent): ?string
    {
        $agente = trim((string) $userAgent);

        if ($agente === '') {
            return null;
        }

        $navegador = self::primeiro(self::NAVEGADORES, $agente);
        $sistema = self::primeiro(self::SISTEMAS, $agente);

        return match (true) {
            $navegador !== null && $sistema !== null => "{$navegador} no {$sistema}",
            $navegador !== null => $navegador,
            $sistema !== null => "Outro navegador no {$sistema}",
            // Ferramenta ("curl/8.7.1", "PostmanRuntime/7.43"): o primeiro pedaco ja diz o que e.
            default => Str::limit((string) strtok($agente, ' '), self::TAMANHO_MAXIMO, '…'),
        };
    }

    /** @param array<string, string> $marcadores */
    private static function primeiro(array $marcadores, string $agente): ?string
    {
        foreach ($marcadores as $marcador => $nome) {
            if (str_contains($agente, $marcador)) {
                return $nome;
            }
        }

        return null;
    }
}
