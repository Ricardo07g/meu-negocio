<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Detectores;

use Illuminate\Http\Request;
use JsonException;
use Ricardo07g\GuardaBot\{Carimbo, Sinal};
use Ricardo07g\GuardaBot\Contratos\{Detector, TemModoProprio};

/**
 * Le a carga que o script do navegador envia junto do formulario (ou no
 * cabecalho, em AJAX) e confere a prova de JavaScript.
 *
 * Carga: base64url (sem `=`) de um JSON
 * `{"v":1,"d":"<carimbo>","p":"<sha256 hex de d>","a":["..."],"i":{"c":0,"s":0}}`.
 *
 * - Sem carga: o navegador nao executou o script (ou o POST nao veio da tela).
 * - Carga invalida: tamanho excessivo, formato errado, carimbo ilegivel ou de
 *   outra sessao, prova que nao bate. Carimbo vencido NAO invalida: aba aberta
 *   ha horas continua sendo uma pessoa.
 * - Bandeiras de ambiente (automacao, headless, incoerencia) e contagem de
 *   interacao confiavel vs. sintetica.
 *
 * Os pesos ficam abaixo do limiar de proposito: nenhum sinal daqui bloqueia
 * sozinho. Carga malformada nunca lanca excecao.
 */
class SinaisDoNavegador implements Detector, TemModoProprio
{
    public function __construct(private readonly Carimbo $carimbo) {}

    public function chaveDoModo(): string
    {
        return 'sinais_navegador.modo';
    }

    public function avaliar(Request $request): array
    {
        $cabecalho = $request->header((string) config('guarda-bot.sinais_navegador.cabecalho'));

        // Navegacao comum (GET/HEAD) nao leva carga: so avalia quando o script
        // mandou o cabecalho de proposito.
        if ($request->isMethodSafe() && ! filled($cabecalho)) {
            return [];
        }

        $campo = $request->input((string) config('guarda-bot.sinais_navegador.campo'));
        $bruta = is_string($campo) && $campo !== '' ? $campo : $cabecalho;

        if (! is_string($bruta) || $bruta === '') {
            return [new Sinal('sem_prova_js')];
        }

        $carga = $this->decodificar($bruta, $request);

        if ($carga === null) {
            return [new Sinal('prova_js_invalida')];
        }

        $sinais = [];
        $bandeiras = $carga['a'] ?? [];

        if (array_intersect(['webdriver', 'artefato'], $bandeiras) !== []) {
            $sinais[] = new Sinal('navegador_automatizado');
        }

        if (array_intersect(['headless', 'incoerente'], $bandeiras) !== []) {
            $sinais[] = new Sinal('ambiente_incoerente');
        }

        $interacao = $carga['i'] ?? null;

        if ($interacao !== null) {
            if (! $request->isMethodSafe() && $interacao['c'] === 0) {
                $sinais[] = new Sinal('sem_interacao');
            }

            if ($interacao['s'] > 0) {
                $sinais[] = new Sinal('eventos_sinteticos');
            }
        }

        return $sinais;
    }

    /**
     * @return array{d: string, p: string, a?: list<string>, i?: array{c: int, s: int}}|null null quando a carga e invalida
     */
    private function decodificar(string $bruta, Request $request): ?array
    {
        if (strlen($bruta) > (int) config('guarda-bot.sinais_navegador.tamanho_maximo', 4096)) {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $bruta) !== 1) {
            return null;
        }

        $json = base64_decode(strtr($bruta, '-_', '+/'), true);

        if ($json === false) {
            return null;
        }

        try {
            $carga = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($carga) || ! is_string($carga['d'] ?? null) || ! is_string($carga['p'] ?? null)) {
            return null;
        }

        if (array_key_exists('a', $carga) && (! is_array($carga['a']) || ! array_is_list($carga['a']) || array_filter($carga['a'], 'is_string') !== $carga['a'])) {
            return null;
        }

        if (array_key_exists('i', $carga) && (! is_array($carga['i']) || ! is_int($carga['i']['c'] ?? null) || ! is_int($carga['i']['s'] ?? null))) {
            return null;
        }

        $leitura = $this->carimbo->ler($carga['d'], $request);

        if ($leitura === null || ! $leitura->daMesmaSessao) {
            return null;
        }

        if (! hash_equals(hash('sha256', $carga['d']), $carga['p'])) {
            return null;
        }

        return $carga;
    }
}
