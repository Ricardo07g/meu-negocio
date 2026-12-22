<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Support;

/**
 * "Chrome no Windows": o que o Admin le num pedido de computador (ADR-0037). So o rotulo e
 * guardado — o User-Agent cru nao. A ordem importa: Edge e Opera se declaram Chrome, e o Chrome
 * se declara Safari; iPhone, iPad e Android vem antes de macOS e Linux pelo mesmo motivo.
 */
final class RotuloDoNavegador
{
    private const DESCONHECIDO = 'Navegador desconhecido';

    /** @var array<string, string> trecho do UA => navegador */
    private const NAVEGADORES = [
        'Edg/' => 'Edge',
        'EdgiOS/' => 'Edge',
        'OPR/' => 'Opera',
        'Firefox/' => 'Firefox',
        'FxiOS/' => 'Firefox',
        'CriOS/' => 'Chrome',
        'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ];

    /** @var array<string, string> trecho do UA => sistema */
    private const SISTEMAS = [
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'Android' => 'Android',
        'Windows' => 'Windows',
        'Mac OS X' => 'macOS',
        'CrOS' => 'ChromeOS',
        'Linux' => 'Linux',
    ];

    public static function de(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;

        $navegador = self::primeiro(self::NAVEGADORES, $userAgent);
        $sistema = self::primeiro(self::SISTEMAS, $userAgent);

        if ($navegador === null || $sistema === null) {
            return self::DESCONHECIDO;
        }

        return "{$navegador} no {$sistema}";
    }

    /** @param array<string, string> $mapa */
    private static function primeiro(array $mapa, string $userAgent): ?string
    {
        foreach ($mapa as $trecho => $nome) {
            if (str_contains($userAgent, $trecho)) {
                return $nome;
            }
        }

        return null;
    }
}
