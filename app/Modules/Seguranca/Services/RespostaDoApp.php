<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Symfony\Component\HttpFoundation\Response;

/**
 * Como o app responde as decisoes do GuardaBot (parte 2, fase B). `ExigirVerificacao`
 * vira "confirme que e voce" (codigo do 2FA ou senha); `Permitir` e `Recusar` ficam com o
 * pacote — null em `Recusar` faz o pacote usar a resposta padrao (recusar nunca relaxa).
 */
class RespostaDoApp implements RespostaADecisao
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
    {
        if ($decisao !== Decisao::ExigirVerificacao) {
            return null;
        }

        // Sem sessao autenticada nao ha identidade a confirmar; nas rotas livres pedir
        // confirmacao seria laco (a propria tela, o logout, a verificacao de e-mail).
        if ($request->user() === null || ! $request->hasSession() || $this->confirmacao->rotaLivre($request)) {
            return null;
        }

        return $this->confirmacao->valida($request) ? null : $this->confirmacao->pedir($request);
    }
}
