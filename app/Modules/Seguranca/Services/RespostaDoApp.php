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
 *
 * Em risco alto, antes de tudo: se a conta acabou de ser suspensa (o ouvinte do
 * `AutomacaoSuspeita` roda antes desta resposta), a sessao e encerrada como no
 * `verificar.conta` — a requisicao que suspendeu nao e servida, nem com a confirmacao valida.
 */
class RespostaDoApp implements RespostaADecisao
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
        private SuspensaoDeConta $suspensao,
        private EncerramentoDeSessao $encerramento,
    ) {}

    public function responder(Request $request, Decisao $decisao, NivelDeRisco $nivel): ?Response
    {
        if ($decisao === Decisao::Permitir) {
            return null;
        }

        $usuario = $request->user();

        // Sem sessao autenticada nao ha identidade a confirmar nem sessao a encerrar.
        if ($usuario === null || ! $request->hasSession()) {
            return null;
        }

        // So o risco alto suspende: a consulta ao banco fica fora do caminho comum.
        if ($nivel === NivelDeRisco::Alto && $this->suspensao->suspensaNoBanco($usuario->getAuthIdentifier())) {
            return $this->encerramento->encerrar($request, SuspensaoDeConta::MENSAGEM);
        }

        // Nas rotas livres pedir confirmacao seria laco (a propria tela, o logout, a
        // verificacao de e-mail).
        if ($decisao !== Decisao::ExigirVerificacao || $this->confirmacao->rotaLivre($request)) {
            return null;
        }

        return $this->confirmacao->valida($request) ? null : $this->confirmacao->pedir($request);
    }
}
