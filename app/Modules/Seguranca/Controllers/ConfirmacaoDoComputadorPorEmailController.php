<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Exceptions\NegocioException;
use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use Carbon\CarbonImmutable;
use Illuminate\Http\{Request, Response};

/**
 * O link do e-mail do Admin (spec 2026-12-22, 8.6). Rota publica — o Admin pode abri-lo no celular,
 * sem login —, assinada, temporaria (30 min) e com um token de uso unico (so o hash no banco).
 *
 * O GET so mostra a pagina com o botao: antivirus e pre-visualizacao de e-mail abrem links sozinhos.
 * Quem aprova e o POST (mesma URL assinada, com o GuardaBot). A assinatura cobre o caminho e os
 * parametros (nao o host: o link e montado no `app.url`). Ela e conferida aqui e nao
 * pelo middleware `signed`: link vencido ou adulterado recebe a mesma pagina clara (410), sem dizer
 * qual dos motivos.
 */
class ConfirmacaoDoComputadorPorEmailController extends Controller
{
    public function __construct(private readonly ComputadorAutorizado $computador) {}

    public function mostrar(Request $request, int $autorizacao): Response
    {
        $pedido = $this->pedidoDoLink($request, $autorizacao);

        if ($pedido === null) {
            return $this->invalido();
        }

        return response()->view('seguranca::computador-email', [
            'estado' => 'confirmar',
            'pedido' => $pedido,
            'quando' => CarbonImmutable::instance($pedido->pedida_em)->setTimezone((string) config('auditoria.fuso')),
            // Mesmo caminho assinado, relativo: o POST vai ao endereco em que a pagina abriu.
            'acao' => $request->getRequestUri(),
        ]);
    }

    public function confirmar(Request $request, int $autorizacao): Response
    {
        $pedido = $this->pedidoDoLink($request, $autorizacao);

        if ($pedido === null) {
            return $this->invalido();
        }

        try {
            $this->computador->aprovarPorEmail($pedido);
        } catch (NegocioException) {
            // Decidido entre a pagina e o clique (outra aba, link reenviado): o link ja nao vale.
            return $this->invalido();
        }

        return response()->view('seguranca::computador-email', ['estado' => 'pronto']);
    }

    private function pedidoDoLink(Request $request, int $id): ?AutorizacaoDeComputador
    {
        $token = $request->query('token');

        // Assinado sem o host (`absolute: false`, ver `ComputadorAutorizado::enviarLinkAoAdmin`).
        if (! $request->hasValidSignature(absolute: false) || ! is_string($token) || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        return $this->computador->pedidoDoLink($id, $token);
    }

    private function invalido(): Response
    {
        return response()->view('seguranca::computador-email', ['estado' => 'invalido'], 410);
    }
}
