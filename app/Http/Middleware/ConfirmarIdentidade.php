<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao};
use App\Modules\Seguranca\Services\{ConfirmacaoDeIdentidade, PoliticaDeConfirmacao};
use App\Modules\Usuario\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Confirme que e voce" (ADR-0028, ADR-0038). Os parametros dizem o que a rota e:
 *
 * - uma **parte** (`exportacoes`, `contas_admin`, `usuarios`, `perfis`, `descontos`): pede so se a rede ligou o
 *   item "Confirmacao de identidade" e marcou a parte, com o metodo e a validade dela. A gestao de
 *   usuarios vira "Contas de Admin" quando o alvo e (ou passa a ser) Admin. A chave do ambiente nao
 *   desliga: e politica da rede.
 * - `email`: excecao sempre ligada, so quando o e-mail muda (Meu Perfil).
 * - `computador`: excecao sempre ligada (aprovar computador); com o item ligado, segue o metodo dele.
 * - `voltar`: marcador de download (a pessoa volta para a pagina de onde clicou e repete).
 *
 * `CONFIRMACAO_IDENTIDADE_MODO=desligado` solta so as excecoes por rota (`email` e `computador`).
 */
class ConfirmarIdentidade
{
    public function __construct(
        private ConfirmacaoDeIdentidade $confirmacao,
        private PoliticaDeConfirmacao $politica,
    ) {}

    public function handle(Request $request, Closure $next, string ...$parametros): Response
    {
        $usuario = $request->user();

        if (! $usuario instanceof Usuario) {
            return $next($request);
        }

        $partes = $this->partes($request, $parametros);

        if ($partes !== []) {
            return $this->politica->exige($usuario->rede, ...$partes)
                ? $this->conferir($request, $next, $usuario, $this->politica->metodo($usuario->rede))
                : $next($request);
        }

        if ($this->desligado()) {
            return $next($request);
        }

        if (in_array('computador', $parametros, true)) {
            return $this->conferir($request, $next, $usuario, $this->politica->metodo($usuario->rede));
        }

        if (in_array('email', $parametros, true) && ! $this->campoMudou($request, 'email')) {
            return $next($request);
        }

        return $this->conferir($request, $next, $usuario, MetodoDeConfirmacao::SenhaOuCodigo);
    }

    /**
     * "So o codigo": quem nao tem 2FA nao confirma (ve a tela que explica) e a janela aberta com a
     * senha nao serve. "Senha ou codigo": qualquer janela valida.
     */
    private function conferir(Request $request, Closure $next, Usuario $usuario, MetodoDeConfirmacao $metodo): Response
    {
        if ($metodo === MetodoDeConfirmacao::SoCodigo) {
            if (! $usuario->temDoisFatoresAtivo()) {
                return $this->confirmacao->explicarQueFaltaO2fa($request);
            }

            return $this->confirmacao->validaPorSegundoFator($request) ? $next($request) : $this->confirmacao->pedir($request);
        }

        return $this->confirmacao->valida($request) ? $next($request) : $this->confirmacao->pedir($request);
    }

    /**
     * @param  list<string>  $parametros
     * @return list<ParteDaConfirmacao>
     */
    private function partes(Request $request, array $parametros): array
    {
        $partes = [];

        foreach ($parametros as $parametro) {
            $parte = ParteDaConfirmacao::tryFrom($parametro);

            if ($parte !== null) {
                array_push($partes, ...$this->politica->partesDaAcao($request, $parte));
            }
        }

        return array_values(array_unique($partes, SORT_REGULAR));
    }

    /**
     * So `desligado` (sem diferenciar maiuscula, espacos nas pontas ignorados) desliga. Qualquer
     * outro valor vale como o padrao `ativo`: um erro de digitacao na variavel nunca abre as
     * excecoes.
     */
    private function desligado(): bool
    {
        return strtolower(trim((string) config('seguranca.confirmacao_identidade.modo'))) === 'desligado';
    }

    private function campoMudou(Request $request, string $campo): bool
    {
        $atual = $request->user()?->getAttribute($campo);

        return mb_strtolower(trim((string) $request->input($campo))) !== mb_strtolower(trim((string) $atual));
    }
}
