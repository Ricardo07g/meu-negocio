<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Contratos;

use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Symfony\Component\HttpFoundation\Response;

/**
 * Como a aplicacao responde a uma decisao do GuardaBot. O binding padrao
 * (`RespostaPadrao`) so recusa; a aplicacao registra o seu para, por exemplo,
 * pedir uma nova autenticacao quando a decisao for `ExigirVerificacao`.
 *
 * Devolver null deixa a requisicao seguir para `ExigirVerificacao`. Para
 * `Recusar`, null NAO relaxa a recusa: o GuardaBot usa a resposta padrao.
 */
interface RespostaADecisao
{
    public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response;
}
