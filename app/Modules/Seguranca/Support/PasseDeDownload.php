<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Support;

use Illuminate\Http\Request;

/**
 * Passagem de uso unico do modo "a cada download" (`ModoExportacao::CadaDownload`, spec
 * 2026-12-20, secao 6). Mora na sessao e guarda so a URL e horarios — nada de codigo nem dado
 * pessoal.
 *
 * O ciclo:
 * 1. o download sem passagem e barrado pelo `exportar.exige.2fa`, que chama `pedir()` (a URL exata
 *    que pediu o codigo) depois de `ConfirmacaoDeIdentidade::pedir()` (que descarta o pedido
 *    anterior: um codigo pedido por outra acao nunca vira passagem deste download);
 * 2. um acerto por codigo do app ou de recuperacao no "Confirme que e voce" chama `emitir()`, que
 *    troca o pedido fresco pela passagem; a senha so descarta o pedido;
 * 3. o download com a mesma `fullUrl()`, dentro da validade, chama `consumir()`, que apaga a
 *    passagem: o seguinte pede outro codigo.
 *
 * O pedido espera o codigo por 15 minutos; a passagem espera o download por 5.
 */
final class PasseDeDownload
{
    /** Os downloads que o modo cobre: entregam o arquivo. Pedir o extrato fica de fora. */
    public const ROTAS = ['contas.exportacoes.baixar', 'auditoria.exportar', 'auditoria.pdf'];

    /**
     * Quanto o PEDIDO (o download barrado) espera pelo codigo: a pessoa pode demorar a achar o
     * celular. Vencido, o codigo confirma a identidade, mas nao vira passagem.
     */
    public const VALIDADE_PEDIDO_MINUTOS = 15;

    /** Quanto a PASSAGEM (codigo ja conferido) espera pelo download: uso imediato. */
    public const VALIDADE_PASSE_MINUTOS = 5;

    public const CHAVE_PEDIDO = 'seguranca.download_pedido';

    public const CHAVE_PASSE = 'seguranca.download_passe';

    /** Atributo da requisicao (nao da sessao): a passagem emitida pela confirmacao em curso. */
    private const ATRIBUTO_EMITIDO = 'seguranca.download_passe_emitido';

    /** Guarda o download exato que pediu o codigo (URL inteira, com a query string). */
    public function pedir(Request $request): void
    {
        $request->session()->put(self::CHAVE_PEDIDO, [
            'url' => $request->fullUrl(),
            'em' => now()->timestamp,
        ]);
    }

    /** Outra confirmacao (outra acao, ou a senha) toma o lugar do pedido: ele nao vira passagem. */
    public function descartarPedido(Request $request): void
    {
        $request->session()->forget(self::CHAVE_PEDIDO);
    }

    /**
     * So num acerto por segundo fator (codigo do app ou de recuperacao): troca o pedido fresco pela
     * passagem. Sem pedido, ou com ele vencido (15 min), nada nasce — e o pedido some de qualquer jeito.
     */
    public function emitir(Request $request): void
    {
        $pedido = $request->session()->pull(self::CHAVE_PEDIDO);

        if (! is_array($pedido) || ! is_string($pedido['url'] ?? null) || ! is_int($pedido['em'] ?? null)
            || now()->timestamp - $pedido['em'] > self::VALIDADE_PEDIDO_MINUTOS * 60) {
            return;
        }

        $request->session()->put(self::CHAVE_PASSE, [
            'url' => $pedido['url'],
            'expira' => now()->addMinutes(self::VALIDADE_PASSE_MINUTOS)->timestamp,
        ]);
        $request->attributes->set(self::ATRIBUTO_EMITIDO, $pedido['url']);
    }

    /**
     * Libera o download se a passagem e desta URL exata e esta na validade, e a apaga. Passagem
     * vencida tambem e apagada; a de outro arquivo continua valendo para o arquivo dela.
     */
    public function consumir(Request $request): bool
    {
        $passe = $request->session()->get(self::CHAVE_PASSE);

        if (! is_array($passe) || ! is_string($passe['url'] ?? null) || ! is_int($passe['expira'] ?? null)
            || now()->timestamp > $passe['expira']) {
            $request->session()->forget(self::CHAVE_PASSE);

            return false;
        }

        if ($passe['url'] !== $request->fullUrl()) {
            return false;
        }

        $request->session()->forget(self::CHAVE_PASSE);

        return true;
    }

    /**
     * A URL da passagem que a confirmacao desta requisicao acabou de emitir (null se nenhuma). Quem
     * a manda ao navegador confere antes que e do proprio site.
     */
    public function emitidoAgora(Request $request): ?string
    {
        $url = $request->attributes->get(self::ATRIBUTO_EMITIDO);

        return is_string($url) ? $url : null;
    }
}
