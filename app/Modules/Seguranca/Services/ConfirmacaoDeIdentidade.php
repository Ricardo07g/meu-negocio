<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auth\Enums\ResultadoCodigo;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, ResultadoConfirmacao};
use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Seguranca\Support\PasseDeDownload;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\{Auth, Hash, Log, RateLimiter};
use Symfony\Component\HttpFoundation\Response;

/**
 * "Confirme que e voce" (GuardaBot parte 2, fase B): janela de N minutos por sessao,
 * com codigo do 2FA (ou de recuperacao) ou a senha, e limite de tentativas. A Task de
 * risco usa `exigir()` para forcar a confirmacao; o middleware `confirmar.identidade`
 * usa `valida()` nas rotas criticas e o `exportar.exige.2fa`, `validaPorSegundoFator()`.
 */
class ConfirmacaoDeIdentidade
{
    public const CHAVE_CONFIRMADA_EM = 'seguranca.identidade_confirmada_em';

    /**
     * Como a janela foi aberta: `codigo` (app autenticador), `recuperacao` (codigo de
     * recuperacao) ou `senha`. Gravada junto com CHAVE_CONFIRMADA_EM; sessao sem ela (aberta
     * antes desta marca) vale como aberta por senha.
     */
    public const CHAVE_CONFIRMADA_POR = 'seguranca.identidade_confirmada_por';

    /** Os caminhos de `CHAVE_CONFIRMADA_POR` que sao segundo fator. */
    private const SEGUNDO_FATOR = ['codigo', 'recuperacao'];

    /** Recusa de `confere()`: codigo do app certo, de um passo ja usado. */
    private const JA_USADO = 'ja_usado';

    public const CHAVE_EXIGIDA = 'seguranca.confirmacao_exigida';

    public const CHAVE_DESTINO = 'seguranca.identidade_destino';

    public const CHAVE_DESTINO_REPETIR = 'seguranca.identidade_destino_repetir';

    /**
     * Parametro reservado do middleware (`confirmar.identidade:voltar`), nao nome de campo: a rota
     * e um download (GET que devolve anexo). Depois de confirmar, a pessoa volta para a pagina de
     * onde clicou e repete — voltar para a URL do arquivo baixaria o arquivo e deixaria a tela de
     * confirmacao parada no lugar.
     */
    public const VOLTAR = 'voltar';

    public const MENSAGEM_FALTA_2FA = 'Sua rede pede o código do celular para esta ação. Configure a verificação em duas etapas no Meu Perfil.';

    public function __construct(
        private DoisFatoresService $doisFatores,
        private BloqueioDeConta $bloqueio,
        private PasseDeDownload $passe,
        private PoliticaDeConfirmacao $politica,
    ) {}

    /**
     * Chave do contador de tentativas erradas da pessoa (por conta, nao por sessao). O bloqueio
     * de conta zera este contador: o bloqueio o substitui (BloqueioDeConta).
     */
    public static function chaveDasTentativas(Usuario $usuario): string
    {
        return 'confirmacao-identidade:'.$usuario->getKey();
    }

    public function valida(Request $request): bool
    {
        $session = $request->session();

        if ($this->exigida($request)) {
            return false;
        }

        $em = $session->get(self::CHAVE_CONFIRMADA_EM);

        return is_int($em) && now()->timestamp - $em <= $this->minutosDaJanela($request) * 60;
    }

    /**
     * Janela valida E aberta por segundo fator (codigo do app ou de recuperacao, nunca a senha):
     * o que a exportacao pede quando a rede exige a verificacao em duas etapas para exportar.
     * Uma janela aberta com a senha — por exemplo, antes de a pessoa ligar o 2FA — nao serve.
     */
    public function validaPorSegundoFator(Request $request): bool
    {
        return $this->valida($request)
            && in_array($request->session()->get(self::CHAVE_CONFIRMADA_POR), self::SEGUNDO_FATOR, true);
    }

    /** Forca a confirmacao na proxima rota critica, mesmo dentro da janela. */
    public function exigir(Request $request): void
    {
        $request->session()->put(self::CHAVE_EXIGIDA, true);
    }

    public function exigida(Request $request): bool
    {
        return (bool) $request->session()->get(self::CHAVE_EXIGIDA, false);
    }

    public function metodo(Usuario $usuario): string
    {
        return $usuario->temDoisFatoresAtivo() ? 'codigo' : 'senha';
    }

    /**
     * Rotas que nunca pedem confirmacao, venha o pedido de onde vier: a propria tela, o
     * logout e a verificacao de e-mail. Sem isso, a exigencia vira laco de redirecionamento.
     */
    public function rotaLivre(Request $request): bool
    {
        return $request->routeIs('identidade.*', 'logout', 'verificacao.*');
    }

    /**
     * A resposta unica de "confirme que e voce": guarda para onde a pessoa ia e a manda
     * para a tela (JSON: 423 com o endereco da tela). Usada pelo `confirmar.identidade`,
     * pelo `verificar.conta` (confirmacao exigida por risco) e pela resposta do app ao GuardaBot.
     *
     * Toda confirmacao nova descarta o pedido de download pendente (modo "a cada download"): o
     * codigo digitado para esta acao nao vira passagem. O `exportar.exige.2fa` registra o pedido do
     * download depois de chamar este metodo.
     */
    public function pedir(Request $request): Response
    {
        $this->passe->descartarPedido($request);
        $this->guardarDestino($request);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Confirme sua identidade para continuar.',
                'confirmar_url' => route('identidade.confirmar'),
            ], 423);
        }

        return redirect()->route('identidade.confirmar');
    }

    /**
     * "So o codigo do app" e a pessoa sem 2FA (ADR-0038): nada a confirmar ainda — a tela explica e
     * leva ao Meu Perfil; em JSON, 403 com o endereco para configurar.
     */
    public function explicarQueFaltaO2fa(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => self::MENSAGEM_FALTA_2FA,
                'exige_2fa' => true,
                'perfil_url' => route('perfil.index', ['aba' => 'seguranca']),
            ], 403);
        }

        return redirect()->route('seguranca.exige-2fa');
    }

    /**
     * Em GET de tela guarda a URL atual; em GET por AJAX/JSON, em download (rota com
     * `confirmar.identidade:voltar`) e nos demais metodos, a pagina anterior (a tela que fez a
     * chamada ou onde o formulario estava), com o aviso para repetir — voltar para a URL de uma
     * chamada JSON mostraria o JSON cru, e para a de um download deixaria a tela parada.
     *
     * A marca do download e lida da rota, nao do chamador: a confirmacao exigida por risco
     * (`verificar.conta`) e a resposta ao volume tambem passam por aqui.
     */
    public function guardarDestino(Request $request): void
    {
        $download = $this->rotaDeDownload($request);
        $leitura = $request->isMethod('GET') && ! $download;
        $url = $leitura && ! $request->expectsJson() ? $request->fullUrl() : url()->previous();

        // Download sem pagina anterior conhecida (sem Referer e a ultima tela foi o proprio
        // arquivo): nenhum destino — depois de confirmar, o painel.
        if ($download && $url === $request->fullUrl()) {
            $request->session()->forget([self::CHAVE_DESTINO, self::CHAVE_DESTINO_REPETIR]);

            return;
        }

        if ($url === route('identidade.confirmar') || $url === route('identidade.confirmar.enviar')) {
            return;
        }

        $request->session()->put(self::CHAVE_DESTINO, $url);
        $request->session()->put(self::CHAVE_DESTINO_REPETIR, ! $leitura);
    }

    private function rotaDeDownload(Request $request): bool
    {
        $rota = $request->route();

        return $rota instanceof Route && self::ehRotaDeDownload($rota);
    }

    /**
     * A rota e um download: algum `confirmar.identidade:...` dela leva o marcador `voltar`
     * (ex.: `confirmar.identidade:exportacoes,voltar`). ADR-0038.
     */
    public static function ehRotaDeDownload(Route $rota): bool
    {
        foreach ($rota->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'confirmar.identidade:')
                && in_array(self::VOLTAR, explode(',', substr($middleware, strlen('confirmar.identidade:'))), true)) {
                return true;
            }
        }

        return false;
    }

    /** So devolve destino do proprio site (nunca um endereco externo). */
    public function destino(Request $request): ?string
    {
        return $this->doProprioSite($request, $request->session()->get(self::CHAVE_DESTINO));
    }

    /** A URL, se for do proprio site; senao (externa, relativa ou nem texto), null. */
    public function doProprioSite(Request $request, mixed $url): ?string
    {
        if (! is_string($url) || parse_url($url, PHP_URL_HOST) !== $request->getHost()) {
            return null;
        }

        return $url;
    }

    public function destinoEraAcao(Request $request): bool
    {
        return (bool) $request->session()->get(self::CHAVE_DESTINO_REPETIR, false);
    }

    public function tentar(Request $request, Usuario $usuario, string $valor): ResultadoConfirmacao
    {
        $chave = self::chaveDasTentativas($usuario);
        $limite = (int) config('seguranca.confirmacao_identidade.tentativas', 5);

        if (RateLimiter::tooManyAttempts($chave, $limite)) {
            return ResultadoConfirmacao::Aguardar;
        }

        $conferidaPor = $this->confere($usuario, $valor);

        if ($conferidaPor !== null && $conferidaPor !== self::JA_USADO) {
            $request->session()->put(self::CHAVE_CONFIRMADA_EM, now()->timestamp);
            $request->session()->put(self::CHAVE_CONFIRMADA_POR, $conferidaPor);
            $request->session()->forget(self::CHAVE_EXIGIDA);
            RateLimiter::clear($chave);

            // Modo "a cada download": so o segundo fator transforma o pedido do download em passagem.
            in_array($conferidaPor, self::SEGUNDO_FATOR, true)
                ? $this->passe->emitir($request)
                : $this->passe->descartarPedido($request);

            activity('acessos')
                ->performedOn($usuario)
                ->causedBy($usuario)
                ->log(DescricaoAtividade::IdentidadeConfirmada->value);

            return ResultadoConfirmacao::Confirmada;
        }

        if ($conferidaPor === self::JA_USADO) {
            $this->registrarCodigoJaUsado($usuario);

            return ResultadoConfirmacao::JaUsado;
        }

        return $this->contarErro($usuario, OrigemDoBloqueio::Confirmacao);
    }

    /**
     * Codigo do app certo, de um passo de 30 s ja consumido (anti-replay): recusado, mas nao e erro
     * de quem digita — nao anda o contador do bloqueio nem vai para a trilha como recusa. Fica so
     * a linha no log `seguranca`, com ids (nunca o codigo).
     */
    public function registrarCodigoJaUsado(Usuario $usuario): void
    {
        Log::channel(config('seguranca.log_canal'))->info('Confirmação de identidade: código já usado', [
            'evento' => 'seguranca.identidade_codigo_ja_usado',
            'usuario_id' => $usuario->getKey(),
            'rede_id' => $usuario->rede_id,
        ]);
    }

    /**
     * Um erro de codigo fora desta tela (Configuracoes): soma no mesmo contador da confirmacao
     * (por conta), deixa o mesmo rastro de uma recusa e, no 5o, bloqueia a conta com a origem dada.
     * Devolve `Recusada` ou `Estourada`; o chamador encerra a sessao no estouro.
     */
    public function registrarErroDeCodigo(Usuario $usuario, OrigemDoBloqueio $origem): ResultadoConfirmacao
    {
        return $this->contarErro($usuario, $origem);
    }

    private function contarErro(Usuario $usuario, OrigemDoBloqueio $origem): ResultadoConfirmacao
    {
        $limite = (int) config('seguranca.confirmacao_identidade.tentativas', 5);
        $erros = RateLimiter::hit(self::chaveDasTentativas($usuario), (int) config('seguranca.confirmacao_identidade.decaimento_segundos', 600));

        Log::channel(config('seguranca.log_canal'))->warning('Confirmação de identidade recusada', [
            'evento' => 'seguranca.identidade_recusada',
            'usuario_id' => $usuario->getKey(),
        ]);

        activity('acessos')
            ->performedOn($usuario)
            ->causedBy($usuario)
            ->log(DescricaoAtividade::IdentidadeRecusada->value);

        return $erros >= $limite ? $this->estourar($usuario, $origem) : ResultadoConfirmacao::Recusada;
    }

    /**
     * O texto fixo das tentativas restantes (spec 7.2), vazio sem tentativas. Uma copia no PHP (o
     * componente do codigo e o campo de senha da confirmacao) e uma no JS (`textoRestantes`).
     */
    public static function textoDasTentativasRestantes(?int $restantes): string
    {
        if ($restantes === null || $restantes <= 0) {
            return '';
        }

        $depois = 'Depois disso, sua sessão é encerrada e a conta fica bloqueada por 10 minutos.';

        return $restantes === 1 ? "Resta 1 tentativa. {$depois}" : "Restam {$restantes} tentativas. {$depois}";
    }

    /**
     * O 5o erro (`registrarErroDeCodigo` estourou) num formulario comum: encerra a sessao e leva ao
     * login com a mensagem do bloqueio (ou da suspensao, se uma veio por outro caminho ao mesmo
     * tempo). O banco e relido so por defesa.
     */
    public function encerrarPorBloqueio(Request $request, Usuario $usuario, OrigemDoBloqueio $origem): RedirectResponse
    {
        $usuario->refresh();
        $mensagem = $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : $this->bloqueio->mensagem($usuario, $origem);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('erro', $mensagem);
    }

    /** Quantas tentativas erradas ainda cabem antes de a sessao ser encerrada. */
    public function tentativasRestantes(Usuario $usuario): int
    {
        return max(0, RateLimiter::remaining(
            self::chaveDasTentativas($usuario),
            (int) config('seguranca.confirmacao_identidade.tentativas', 5),
        ));
    }

    /** Minutos (arredondados para cima, minimo 1) ate o limite de tentativas liberar. */
    public function minutosParaTentarDeNovo(Usuario $usuario): int
    {
        $segundos = RateLimiter::availableIn(self::chaveDasTentativas($usuario));

        return max(1, (int) ceil($segundos / 60));
    }

    /**
     * Qual caminho conferiu (`codigo`, `recuperacao` ou `senha`), ou null se nenhum. `ja_usado`
     * (JA_USADO) e uma recusa: o codigo do app certo, mas de um passo de 30 s ja consumido
     * (anti-replay) — a tela pede para esperar o proximo em vez de dizer que esta errado.
     *
     * @return 'codigo'|'recuperacao'|'senha'|'ja_usado'|null
     */
    private function confere(Usuario $usuario, string $valor): ?string
    {
        if ($this->metodo($usuario) === 'senha') {
            return Hash::check($valor, (string) $usuario->password) ? 'senha' : null;
        }

        // Codigo do app: exatamente 6 digitos (espacos ignorados). O resto e codigo de recuperacao,
        // que o DoisFatoresService aceita com ou sem hifen, com espaco e em minusculas — decidir
        // pelo hifen gastava uma tentativa de TOTP com um codigo de recuperacao valido.
        $codigo = preg_replace('/\s+/', '', $valor) ?? '';

        if (preg_match('/^\d{6}$/', $codigo) === 1) {
            return match ($this->doisFatores->conferirCodigo($usuario, $codigo)) {
                ResultadoCodigo::Valido => 'codigo',
                ResultadoCodigo::JaUsado => self::JA_USADO,
                ResultadoCodigo::Invalido => null,
            };
        }

        return $this->doisFatores->usarCodigoRecuperacao($usuario, trim($valor)) ? 'recuperacao' : null;
    }

    /**
     * Cinco erros: a conta e bloqueada ANTES de qualquer outra coisa (a protecao nao espera o
     * evento); o chamador encerra a sessao e mostra a mensagem do bloqueio.
     */
    private function estourar(Usuario $usuario, OrigemDoBloqueio $origem = OrigemDoBloqueio::Confirmacao): ResultadoConfirmacao
    {
        $this->bloqueio->bloquear($usuario, $origem);

        Log::channel(config('seguranca.log_canal'))->warning('Confirmação de identidade: tentativas esgotadas', [
            'evento' => 'seguranca.identidade_estourada',
            'usuario_id' => $usuario->getKey(),
            // Separa a troca de senha (esquecimento) dos estouros que podem ser automacao.
            'origem' => $origem->value,
        ]);

        // Na troca de senha obrigatoria so se digita a senha antiga, e num pedido por incidente a
        // equipe inteira o faz ao mesmo tempo: esquecer nao e sinal de automacao. Fica o bloqueio de
        // 10 min (e os avisos dele), sem o evento que suspende quem nao e Admin (ADR-0034).
        if ($origem === OrigemDoBloqueio::TrocaDeSenha) {
            return ResultadoConfirmacao::Estourada;
        }

        // A sessao de quem estourou e encerrada pelo chamador ao receber `Estourada`: um ouvinte
        // que falhe (ou nem consiga ser montado) nao pode impedir isso.
        try {
            event(new ConfirmacaoDeIdentidadeEstourada((int) $usuario->getKey(), (int) $usuario->rede_id));
        } catch (\Throwable $e) {
            report($e);
        }

        return ResultadoConfirmacao::Estourada;
    }

    /**
     * Quanto a janela aberta vale: com a senha, 5 minutos; com o codigo do app ou de recuperacao, a
     * validade escolhida pela rede de quem confirmou (15 com o item desligado). ADR-0038.
     */
    public function minutosDaJanela(Request $request): int
    {
        if ($request->session()->get(self::CHAVE_CONFIRMADA_POR) === 'senha') {
            return PoliticaDeConfirmacao::MINUTOS_DA_SENHA;
        }

        $usuario = $request->user();

        return $this->politica->minutosDoCodigo($usuario instanceof Usuario ? $usuario->rede : null);
    }
}
