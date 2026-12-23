<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Exceptions\NegocioException;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, MotivoDoEncerramento, SituacaoDaAutorizacao};
use App\Modules\Seguranca\Mail\{ConfirmarComputadorMailable, PedidoDeComputadorMailable};
use App\Modules\Seguranca\Models\AutorizacaoDeComputador;
use App\Modules\Seguranca\Support\RotuloDoNavegador;
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use Carbon\{CarbonImmutable, CarbonInterface};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\{Collection, Str};

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\{Cookie, DB, Log, Mail, RateLimiter, URL};

/**
 * Computador autorizado (ADR-0037, spec 2026-12-22, 8.1 a 8.3). O navegador leva um "cracha" — o
 * cookie `mn_computador`, um token aleatorio que sozinho nao libera nada; no banco fica so o
 * SHA-256 dele. A autorizacao e de uma PESSOA naquele navegador: duas pessoas no mesmo computador
 * sao duas autorizacoes. Toda regra mora aqui; telas, item do catalogo, e-mails e o comando de
 * suporte so chamam este service.
 *
 * As consultas usam `withoutGlobalScopes` com `rede_id` explicito: o service tambem roda sem
 * usuario logado (o link do e-mail, o comando de suporte), quando o escopo da rede nao filtra.
 */
class ComputadorAutorizado
{
    public const COOKIE = 'mn_computador';

    /** 400 dias: o teto que os navegadores aceitam. O prazo de verdade e o da autorizacao, no banco. */
    public const VALIDADE_DO_COOKIE_MINUTOS = 400 * 24 * 60;

    public const MSG_JA_DECIDIDO = 'Este pedido já foi decidido. Atualize a página.';

    public const MSG_PEDIDO_DE_ADMIN = 'O Admin autoriza o próprio computador pelo link do e-mail.';

    public const MSG_PESSOA_FORA = 'Esta pessoa não está mais na equipe.';

    public const MSG_NAO_VALE = 'Esta autorização já não está valendo. Atualize a página.';

    public const MSG_PROPRIO_NAVEGADOR = 'Você não pode revogar o computador que está usando agora.';

    public const MSG_MUITOS_LINKS = 'Você já pediu muitos links. Espere um pouco e confira a caixa de entrada (e o spam).';

    public const MSG_ESPERE_UM_MINUTO = 'Acabamos de enviar um link. Espere um minuto antes de pedir outro.';

    /** Sessao: o dia (fuso da auditoria) em que o cracha foi reemitido pela ultima vez. */
    public const CHAVE_CRACHA_RENOVADO = 'computador.cracha_renovado_em';

    /** Teto de links ao proprio Admin por hora (chegar a tela + reenviar), por pessoa. */
    public const LINKS_POR_HORA = 5;

    // ── Exigencia e cracha ──────────────────────────────────────────────────────

    /** A rede da pessoa ligou o item e o ambiente nao desligou a barreira. Vale para todos, inclusive o Admin. */
    public function exigido(Usuario $usuario): bool
    {
        return ! $this->desligadoNoAmbiente() && (bool) $usuario->rede?->computador_autorizado;
    }

    /** Chave de emergencia: so `desligado` (sem diferenciar maiuscula, espacos ignorados) desliga. */
    public function desligadoNoAmbiente(): bool
    {
        return strtolower(trim((string) config('seguranca.computador_autorizado.modo'))) === 'desligado';
    }

    /** O token do cracha, ou null quando nao ha cookie ou ele nao tem o formato (40 letras e numeros). */
    public function token(Request $request): ?string
    {
        $valor = $request->cookie(self::COOKIE);

        return is_string($valor) && preg_match('/^[A-Za-z0-9]{40}$/', $valor) === 1 ? $valor : null;
    }

    /**
     * O cookie vale 400 dias a partir de quando sai. Reemitido (o mesmo token) uma vez por dia de uso
     * autorizado, nunca vence no meio do expediente de um computador usado ha mais de um ano.
     */
    public function renovarCracha(Request $request): void
    {
        $token = $this->token($request);
        $hoje = now((string) config('auditoria.fuso'))->toDateString();

        if ($token === null || ! $request->hasSession() || $request->session()->get(self::CHAVE_CRACHA_RENOVADO) === $hoje) {
            return;
        }

        $this->emitirCookie($request, $token);
        $request->session()->put(self::CHAVE_CRACHA_RENOVADO, $hoje);
    }

    /** Le o cracha ou cria um (cookie na resposta e ja visivel no resto desta requisicao). */
    public function garantirToken(Request $request): string
    {
        $token = $this->token($request);

        if ($token !== null) {
            return $token;
        }

        $token = Str::random(40);
        $this->emitirCookie($request, $token);

        return $token;
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    // ── Consultas ───────────────────────────────────────────────────────────────

    /** A autorizacao aprovada e no prazo da pessoa neste navegador — e isto que a barreira confere. */
    public function autorizacaoValida(Usuario $usuario, Request $request): ?AutorizacaoDeComputador
    {
        $token = $this->token($request);

        if ($token === null) {
            return null;
        }

        return $this->doNavegador($usuario, $this->hash($token))
            ->where('situacao', SituacaoDaAutorizacao::Aprovada->value)
            ->where('expira_em', '>', now())
            ->latest('id')
            ->first();
    }

    /** O pedido mais recente da pessoa neste navegador, em qualquer situacao (a tela de pedido escolhe o estado por ele). */
    public function ultima(Usuario $usuario, Request $request): ?AutorizacaoDeComputador
    {
        $token = $this->token($request);

        return $token === null ? null : $this->doNavegador($usuario, $this->hash($token))->latest('id')->first();
    }

    /** Quantas autorizacoes estao valendo na rede agora (o aviso da tela e da janela de mudar o prazo). */
    public function validasDaRede(Rede $rede): int
    {
        return $this->daRede((int) $rede->getKey())
            ->where('situacao', SituacaoDaAutorizacao::Aprovada->value)
            ->where('expira_em', '>', now())
            ->count();
    }

    /**
     * Pedidos esperando um Admin: de pessoas comuns, ativas e ainda na equipe (pedido de Admin so se
     * aprova pelo e-mail; pessoa desativada ou excluida nao entra mais, entao o pedido so polui).
     *
     * @return Builder<AutorizacaoDeComputador>
     */
    public function pedidosPendentes(int $redeId)
    {
        return $this->daRede($redeId)
            ->where('situacao', SituacaoDaAutorizacao::Pendente->value)
            ->whereHas('usuario', fn ($q) => $q->withoutGlobalScopes()->where('rede_id', $redeId)->where('ativo', true)->whereNull('suspenso_em')->whereNull('deleted_at'))
            ->whereNotIn('usuario_id', Usuario::withoutGlobalScopes()->where('rede_id', $redeId)->adminsDoSistema()->select('id'));
    }

    /**
     * Este navegador pode ver o sistema? (item desligado, ou autorizacao valida). A barreira libera
     * `identidade.*` num navegador barrado, e o layout daquela tela nao deve mostrar os pedidos.
     */
    public function navegadorLiberado(Usuario $usuario, Request $request): bool
    {
        return ! $this->exigido($usuario) || $this->autorizacaoValida($usuario, $request) !== null;
    }

    /** O numero ao lado de "Computadores" no menu: so para o Admin num navegador liberado e com o 2FA em dia. */
    public function contadorDoMenu(Usuario $usuario, Request $request): int
    {
        if (! $usuario->ehAdminDoSistema() || $usuario->precisaConfigurarDoisFatores() || ! $this->navegadorLiberado($usuario, $request)) {
            return 0;
        }

        return $this->pedidosPendentes((int) $usuario->rede_id)->count();
    }

    /**
     * O sino do Admin: os 5 pedidos mais recentes e o total. Null quando nao ha o que mostrar
     * (item desligado e nenhum pedido) ou quem pergunta nao e Admin.
     *
     * @return array{total: int, itens: Collection<int, AutorizacaoDeComputador>}|null
     */
    public function sino(Usuario $usuario): ?array
    {
        if (! $usuario->ehAdminDoSistema() || ! $this->navegadorLiberado($usuario, request())) {
            return null;
        }

        // Nas telas de identidade a consulta do sino receberia 423 (confirmacao exigida) e a pessoa
        // perderia o codigo que esta digitando: ali o sino nao aparece.
        if (request()->routeIs('identidade.*')) {
            return null;
        }

        $redeId = (int) $usuario->rede_id;
        $total = $this->pedidosPendentes($redeId)->count();

        if ($total === 0 && ! $usuario->rede?->computador_autorizado) {
            return null;
        }

        $itens = $this->pedidosPendentes($redeId)->with('usuario')->latest('pedida_em')->latest('id')->limit(5)->get();

        return ['total' => $total, 'itens' => $itens];
    }

    /**
     * 00:00 (fuso da auditoria) do dia SEGUINTE a "aprovacao + N meses": vale o ultimo dia inteiro
     * e cai na virada — ninguem e barrado no meio do atendimento. Devolvido em UTC.
     */
    public function vencimento(CarbonInterface $aprovadaEm, int $meses): CarbonImmutable
    {
        return CarbonImmutable::instance($aprovadaEm)
            ->setTimezone((string) config('auditoria.fuso'))
            ->addMonthsNoOverflow($meses)
            ->startOfDay()
            ->addDay()
            ->utc();
    }

    // ── Pedido ──────────────────────────────────────────────────────────────────

    /**
     * A pessoa pede autorizacao para este navegador (cria o cracha se faltar). Idempotente: um
     * pedido esperando e reaproveitado (so o nome muda) e uma autorizacao valida volta como esta.
     * A vencida e encerrada e da lugar a um pedido novo. Passado o teto de pedidos esperando por
     * pessoa, o mais antigo e encerrado. Nao envia e-mail: quem chama decide (pelo
     * `wasRecentlyCreated`).
     */
    public function pedir(Usuario $usuario, Request $request, ?string $nome): AutorizacaoDeComputador
    {
        $hash = $this->hash($this->garantirToken($request));
        $nome = $this->limparNome($nome);
        $navegador = RotuloDoNavegador::de($request->userAgent());

        return DB::transaction(function () use ($usuario, $hash, $nome, $navegador): AutorizacaoDeComputador {
            $this->travar($usuario);

            $atual = $this->doNavegador($usuario, $hash)->vivas()->latest('id')->first();

            if ($atual?->estaValida()) {
                return $atual;
            }

            if ($atual?->situacao === SituacaoDaAutorizacao::Pendente) {
                $atual->forceFill(['nome' => $nome ?? $atual->nome, 'navegador' => $navegador])->save();

                return $atual;
            }

            if ($atual?->estaVencida()) {
                $this->encerrar($atual, MotivoDoEncerramento::Vencida);
            }

            $this->abrirEspacoParaUmPedido($usuario);

            $pedido = $this->novaLinha($usuario, $hash, $nome, $navegador);
            $pedido->forceFill(['situacao' => SituacaoDaAutorizacao::Pendente])->save();

            activity('acessos')
                ->performedOn($usuario)
                ->causedBy($usuario)
                ->withProperties(['nome' => $nome, 'navegador' => $navegador])
                ->log(DescricaoAtividade::PediuAutorizacaoDeComputador->value);

            return $pedido;
        });
    }

    /**
     * Cabe um pedido novo sem substituir um aberto? A chegada do Admin a tela (GET) so abre pedido
     * assim: se substituisse, dois navegadores dele esperando se encerrariam um ao outro sem fim
     * (cada um recarrega ao ver o seu encerrado). Pedir de proposito (POST) pode substituir.
     */
    public function temEspacoParaPedido(Usuario $usuario): bool
    {
        $maximo = max(1, (int) config('seguranca.computador_autorizado.max_pendentes', 3));

        return $this->daRede((int) $usuario->rede_id)
            ->where('usuario_id', $usuario->getKey())
            ->where('situacao', SituacaoDaAutorizacao::Pendente->value)
            ->count() < $maximo;
    }

    /** O pedido tem um link do e-mail ainda valendo? */
    public function linkValido(?AutorizacaoDeComputador $pedido): bool
    {
        return $pedido !== null
            && $pedido->situacao === SituacaoDaAutorizacao::Pendente
            && $pedido->link_hash !== null
            && $pedido->link_expira_em?->isFuture() === true;
    }

    /** Endereco absoluto a partir do `app.url` (links de e-mail nao usam o host da requisicao). */
    private function urlDoApp(string $caminho): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($caminho, '/');
    }

    private function emitirCookie(Request $request, string $token): void
    {
        Cookie::queue(Cookie::make(
            self::COOKIE,
            $token,
            self::VALIDADE_DO_COOKIE_MINUTOS,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            'lax',
        ));
        $request->cookies->set(self::COOKIE, $token);
    }

    // ── Avisos ──────────────────────────────────────────────────────────────────

    /** Validade do link de uso unico do e-mail do Admin. */
    public const VALIDADE_DO_LINK_MINUTOS = 30;

    /**
     * E-mail aos Admins da rede (ativos, nao suspensos) sobre um pedido novo. Teto proprio por rede
     * e hora: no dia em que o item e ligado, a equipe pede junto; acima do teto o e-mail e retido
     * (o sino continua mostrando). Envio depois da resposta; falha registrada, nunca derruba o pedido.
     */
    public function avisarAdmins(AutorizacaoDeComputador $pedido): void
    {
        $dono = $this->usuarioDa($pedido);

        if ($dono === null) {
            return;
        }

        $chave = "computador-pedidos:rede:{$pedido->rede_id}";
        $teto = max(1, (int) config('seguranca.computador_autorizado.teto_emails_por_hora', 20));

        if (RateLimiter::tooManyAttempts($chave, $teto)) {
            Log::channel(config('seguranca.log_canal'))->info('Aviso de pedido de computador retido pelo teto', [
                'evento' => 'seguranca.computador_aviso_retido',
                'rede_id' => $pedido->rede_id,
                'autorizacao_id' => $pedido->getKey(),
            ]);

            return;
        }

        RateLimiter::hit($chave, 3600);

        $emails = Usuario::withoutGlobalScopes()
            ->where('rede_id', $pedido->rede_id)
            ->where('ativo', true)
            ->whereNull('suspenso_em')
            ->whereNull('deleted_at')
            ->adminsDoSistema()
            ->pluck('email')
            ->all();

        $mensagem = fn (): PedidoDeComputadorMailable => new PedidoDeComputadorMailable(
            (string) $dono->nome,
            $pedido->nome,
            $pedido->navegador,
            $this->quando($pedido->pedida_em),
            $this->urlDoApp(route('seguranca.computadores', [], false)),
        );

        $this->enviar($emails, $mensagem, (int) $pedido->rede_id);
    }

    /**
     * O link de uso unico ao proprio Admin: um token novo a cada envio (o anterior deixa de valer);
     * no banco so o hash. O link abre uma pagina com o botao — o GET nao aprova nada.
     *
     * Teto de `LINKS_POR_HORA` por Admin, somando a chegada a tela e o "Reenviar": quem tem a senha
     * mas nao o e-mail poderia abrir a tela descartando o cookie a cada vez (cada visita vira um
     * pedido novo) e encher a caixa do Admin. Devolve `false` so quando o teto reteve o envio.
     */
    public function enviarLinkAoAdmin(AutorizacaoDeComputador $pedido): bool
    {
        $dono = $this->donoAtivoDa($pedido);

        if ($dono === null || ! $dono->ehAdminDoSistema() || $pedido->situacao !== SituacaoDaAutorizacao::Pendente) {
            return true;
        }

        $chave = "computador-link:{$dono->getKey()}";

        if (RateLimiter::tooManyAttempts($chave, self::LINKS_POR_HORA)) {
            Log::channel('seguranca')->info('seguranca.computador_link_retido', ['usuario_id' => $dono->getKey(), 'rede_id' => $pedido->rede_id]);

            return false;
        }

        RateLimiter::hit($chave, 3600);

        $token = Str::random(40);
        $expira = now()->addMinutes(self::VALIDADE_DO_LINK_MINUTOS);
        $pedido->forceFill(['link_hash' => $this->hash($token), 'link_expira_em' => $expira])->save();

        // Assinatura so do caminho e dos parametros, na raiz do endereco configurado do app: o link
        // do e-mail nunca depende do host que veio na requisicao.
        $url = $this->urlDoApp(URL::temporarySignedRoute('computador.email.mostrar', $expira, ['autorizacao' => $pedido->getKey(), 'token' => $token], absolute: false));
        $mensagem = fn (): ConfirmarComputadorMailable => new ConfirmarComputadorMailable(
            $pedido->nome,
            $pedido->navegador,
            $this->quando($pedido->pedida_em),
            $url,
        );

        $this->enviar([(string) $dono->email], $mensagem, (int) $pedido->rede_id);

        return true;
    }

    /** O pedido pendente do link: hash do token confere, dentro dos 30 min, de um Admin do sistema. */
    public function pedidoDoLink(int $id, string $token): ?AutorizacaoDeComputador
    {
        // Sem usuario logado (o Admin pode abrir o link no celular): busca sem o escopo da rede,
        // pelo id e pelo hash do token de uso unico.
        $pedido = AutorizacaoDeComputador::withoutGlobalScopes()->find($id);

        if (
            $pedido === null
            || $pedido->situacao !== SituacaoDaAutorizacao::Pendente
            || $pedido->link_hash === null
            || $pedido->link_expira_em === null
            || ! $pedido->link_expira_em->isFuture()
            || ! hash_equals($pedido->link_hash, $this->hash($token))
        ) {
            return null;
        }

        return $this->donoAtivoDa($pedido)?->ehAdminDoSistema() ? $pedido : null;
    }

    // ── Decisoes do Admin ───────────────────────────────────────────────────────

    /** Um Admin da rede aprova o pedido de uma pessoa da equipe (nunca o de outro Admin: esse e pelo e-mail). */
    public function aprovar(AutorizacaoDeComputador $autorizacao, Usuario $admin): void
    {
        $this->exigirAlcada($admin, $autorizacao);

        DB::transaction(function () use ($autorizacao, $admin): void {
            $linha = $this->travarLinha($autorizacao);
            $dono = $this->donoDoPedido($linha);

            $this->aprovarLinha($linha, FormaDeAprovacao::Admin, $admin);

            $this->registrar(DescricaoAtividade::AutorizouComputador, $linha, $dono, $admin, [
                'forma' => FormaDeAprovacao::Admin->value,
                'vale_ate' => $this->ultimoDia($linha),
            ]);
        });
    }

    /** O proprio Admin aprova pelo link de uso unico do e-mail (sem login: pode ser no celular). */
    public function aprovarPorEmail(AutorizacaoDeComputador $autorizacao): void
    {
        DB::transaction(function () use ($autorizacao): void {
            $linha = $this->travarLinha($autorizacao);
            $dono = $this->donoAtivoDa($linha);

            if ($dono === null || ! $dono->ehAdminDoSistema()) {
                throw new NegocioException(self::MSG_JA_DECIDIDO);
            }

            if ($linha->situacao !== SituacaoDaAutorizacao::Pendente) {
                throw new NegocioException(self::MSG_JA_DECIDIDO);
            }

            $this->aprovarLinha($linha, FormaDeAprovacao::Email, null);
            $linha->forceFill(['link_hash' => null, 'link_expira_em' => null])->save();

            $this->registrar(DescricaoAtividade::AutorizouComputador, $linha, $dono, $dono, [
                'forma' => FormaDeAprovacao::Email->value,
                'vale_ate' => $this->ultimoDia($linha),
            ]);
        });
    }

    public function recusar(AutorizacaoDeComputador $autorizacao, Usuario $admin): void
    {
        $this->exigirAlcada($admin, $autorizacao);

        DB::transaction(function () use ($autorizacao, $admin): void {
            $linha = $this->travarLinha($autorizacao);
            // Recusar e faxina, nao da acesso: vale tambem para pessoa desativada ou suspensa.
            $dono = $this->donoDoPedido($linha, exigirAtiva: false);

            $linha->forceFill([
                'situacao' => SituacaoDaAutorizacao::Recusada,
                'decidida_em' => now(),
                'decidida_por_id' => $admin->getKey(),
                'link_hash' => null,
                'link_expira_em' => null,
            ])->save();

            $this->registrar(DescricaoAtividade::RecusouComputador, $linha, $dono, $admin);
        });
    }

    /**
     * Tira uma autorizacao valida. Um Admin pode revogar a de outro Admin (ele volta pelo e-mail),
     * mas nao a do navegador que ele mesmo esta usando — ele se trancaria do lado de fora.
     */
    public function revogar(AutorizacaoDeComputador $autorizacao, Usuario $admin, Request $request): void
    {
        $this->exigirAlcada($admin, $autorizacao);

        DB::transaction(function () use ($autorizacao, $admin, $request): void {
            $linha = $this->travarLinha($autorizacao);

            if (! $linha->estaValida()) {
                throw new NegocioException(self::MSG_NAO_VALE);
            }

            if ($this->ehONavegadorEmUso($linha, $admin, $request)) {
                throw new NegocioException(self::MSG_PROPRIO_NAVEGADOR);
            }

            $this->encerrar($linha, MotivoDoEncerramento::Revogada, $admin);

            // A trilha registra mesmo quando a pessoa ja saiu da equipe (o narrador acha excluidos).
            $dono = $this->usuarioDa($linha, inclusiveExcluido: true);
            if ($dono !== null) {
                $this->registrar(DescricaoAtividade::RevogouComputador, $linha, $dono, $admin);
            }
        });
    }

    /** A autorizacao e a do navegador desta requisicao, do proprio Admin (a tela desabilita o Revogar). */
    public function ehONavegadorEmUso(AutorizacaoDeComputador $autorizacao, Usuario $usuario, Request $request): bool
    {
        $token = $this->token($request);

        return $token !== null
            && $autorizacao->usuario_id === $usuario->getKey()
            && hash_equals($autorizacao->computador_hash, $this->hash($token));
    }

    // ── Configuracoes (ligar o item, mudar o prazo) ─────────────────────────────

    /**
     * Desligar a exigencia encerra os pedidos que esperavam (um UPDATE). Religar depois nao ressuscita
     * pedido velho sem aviso: quem for barrado pede de novo, e os Admins recebem o e-mail. As
     * autorizacoes aprovadas ficam (voltam a valer, dentro do prazo, se ligar de novo).
     */
    public function encerrarPedidosAoDesligar(int $redeId): void
    {
        $this->daRede($redeId)
            ->where('situacao', SituacaoDaAutorizacao::Pendente->value)
            ->update([
                'situacao' => SituacaoDaAutorizacao::Encerrada->value,
                'motivo_encerramento' => MotivoDoEncerramento::ItemDesligado->value,
                'encerrada_em' => now(),
                'link_hash' => null,
                'link_expira_em' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * O Admin que liga o item ou muda o prazo acabou de digitar o codigo do app: o navegador dele
     * fica autorizado na hora, com o prazo vigente da rede — ninguem se tranca no proprio clique.
     */
    public function autorizarNavegadorDoAdmin(Usuario $admin, Request $request): AutorizacaoDeComputador
    {
        $hash = $this->hash($this->garantirToken($request));
        $navegador = RotuloDoNavegador::de($request->userAgent());

        return DB::transaction(function () use ($admin, $hash, $navegador): AutorizacaoDeComputador {
            $this->travar($admin);

            $this->doNavegador($admin, $hash)->vivas()->get()
                ->each(fn (AutorizacaoDeComputador $viva) => $this->encerrar($viva, MotivoDoEncerramento::Substituida));

            $nome = $this->doNavegador($admin, $hash)->whereNotNull('nome')->latest('id')->value('nome');
            $autorizacao = $this->novaLinha($admin, $hash, is_string($nome) ? $nome : null, $navegador);
            $this->aprovarLinha($autorizacao, FormaDeAprovacao::AoConfigurar, $admin);

            return $autorizacao;
        });
    }

    /** Mudar o prazo cancela todas as autorizacoes valendo na rede, numa atualizacao so. Devolve quantas. */
    public function encerrarTodasPorPrazo(Rede $rede): int
    {
        return $this->daRede((int) $rede->getKey())
            ->where('situacao', SituacaoDaAutorizacao::Aprovada->value)
            ->where('expira_em', '>', now())
            ->update([
                'situacao' => SituacaoDaAutorizacao::Encerrada->value,
                'motivo_encerramento' => MotivoDoEncerramento::PrazoAlterado->value,
                'encerrada_em' => now(),
                'updated_at' => now(),
            ]);
    }

    // ── Internos ────────────────────────────────────────────────────────────────

    /** @return Builder<AutorizacaoDeComputador> */
    private function daRede(int $redeId)
    {
        return AutorizacaoDeComputador::withoutGlobalScopes()->where('rede_id', $redeId);
    }

    /** @return Builder<AutorizacaoDeComputador> */
    private function doNavegador(Usuario $usuario, string $hash)
    {
        return $this->daRede((int) $usuario->rede_id)
            ->where('usuario_id', $usuario->getKey())
            ->where('computador_hash', $hash);
    }

    /** Serializa os pedidos da mesma pessoa (duplo clique, duas abas): uma linha viva por navegador. */
    private function travar(Usuario $usuario): void
    {
        Usuario::withoutGlobalScopes()->whereKey($usuario->getKey())->lockForUpdate()->first();
    }

    private function travarLinha(AutorizacaoDeComputador $autorizacao): AutorizacaoDeComputador
    {
        return AutorizacaoDeComputador::withoutGlobalScopes()->whereKey($autorizacao->getKey())->lockForUpdate()->firstOrFail();
    }

    /** Pendente, de uma pessoa comum ainda na equipe. */
    /** @param bool $exigirAtiva aprovar exige a pessoa ativa e nao suspensa; recusar, nao */
    private function donoDoPedido(AutorizacaoDeComputador $linha, bool $exigirAtiva = true): Usuario
    {
        if ($linha->situacao !== SituacaoDaAutorizacao::Pendente) {
            throw new NegocioException(self::MSG_JA_DECIDIDO);
        }

        $dono = $exigirAtiva ? $this->donoAtivoDa($linha) : $this->usuarioDa($linha);

        if ($dono === null) {
            throw new NegocioException(self::MSG_PESSOA_FORA);
        }

        if ($dono->ehAdminDoSistema()) {
            throw new NegocioException(self::MSG_PEDIDO_DE_ADMIN);
        }

        return $dono;
    }

    private function usuarioDa(AutorizacaoDeComputador $linha, bool $inclusiveExcluido = false): ?Usuario
    {
        return Usuario::withoutGlobalScopes()
            ->where('rede_id', $linha->rede_id)
            ->when(! $inclusiveExcluido, fn ($q) => $q->whereNull('deleted_at'))
            ->find($linha->usuario_id);
    }

    /**
     * O dono que ainda pode receber acesso: na equipe, ativo e nao suspenso. Aprovar (pela tela ou
     * pelo link) exige isto — senao a autorizacao ficaria guardada e voltaria a valer numa reativacao.
     */
    private function donoAtivoDa(AutorizacaoDeComputador $linha): ?Usuario
    {
        return Usuario::withoutGlobalScopes()
            ->where('rede_id', $linha->rede_id)
            ->whereNull('deleted_at')
            ->where('ativo', true)
            ->whereNull('suspenso_em')
            ->find($linha->usuario_id);
    }

    private function exigirAlcada(Usuario $admin, AutorizacaoDeComputador $autorizacao): void
    {
        if (! $admin->ehAdminDoSistema() || (int) $admin->rede_id !== (int) $autorizacao->rede_id) {
            throw new AuthorizationException('Esta ação não é permitida.');
        }
    }

    private function abrirEspacoParaUmPedido(Usuario $usuario): void
    {
        $maximo = max(1, (int) config('seguranca.computador_autorizado.max_pendentes', 3));

        $pendentes = $this->daRede((int) $usuario->rede_id)
            ->where('usuario_id', $usuario->getKey())
            ->where('situacao', SituacaoDaAutorizacao::Pendente->value)
            ->orderBy('pedida_em')
            ->orderBy('id')
            ->get();

        foreach ($pendentes->take(max(0, $pendentes->count() - $maximo + 1)) as $antigo) {
            $this->encerrar($antigo, MotivoDoEncerramento::Substituida);
        }
    }

    private function novaLinha(Usuario $usuario, string $hash, ?string $nome, string $navegador): AutorizacaoDeComputador
    {
        $linha = new AutorizacaoDeComputador;
        $linha->forceFill([
            'rede_id' => $usuario->rede_id,
            'usuario_id' => $usuario->getKey(),
            'computador_hash' => $hash,
            'nome' => $nome,
            'navegador' => $navegador,
            'pedida_em' => now(),
        ]);

        return $linha;
    }

    private function aprovarLinha(AutorizacaoDeComputador $linha, FormaDeAprovacao $forma, ?Usuario $por): void
    {
        $meses = (int) (Rede::query()->whereKey($linha->rede_id)->value('computador_autorizado_meses') ?? 3);

        $linha->forceFill([
            'situacao' => SituacaoDaAutorizacao::Aprovada,
            'decidida_em' => now(),
            'decidida_por_id' => $por?->getKey(),
            'forma' => $forma,
            'expira_em' => $this->vencimento(now(), $meses),
        ])->save();
    }

    private function encerrar(AutorizacaoDeComputador $linha, MotivoDoEncerramento $motivo, ?Usuario $por = null): void
    {
        $linha->forceFill([
            'situacao' => SituacaoDaAutorizacao::Encerrada,
            'motivo_encerramento' => $motivo,
            'encerrada_em' => now(),
            'encerrada_por_id' => $por?->getKey(),
            'link_hash' => null,
            'link_expira_em' => null,
        ])->save();
    }

    /** O ultimo dia inteiro da autorizacao, no fuso da auditoria (o `expira_em` e a virada seguinte). */
    private function ultimoDia(AutorizacaoDeComputador $linha): ?string
    {
        return $linha->expira_em
            ? CarbonImmutable::instance($linha->expira_em)->setTimezone((string) config('auditoria.fuso'))->subDay()->format('Y-m-d')
            : null;
    }

    /** "22/12/2026 às 12:00" no fuso da auditoria. */
    private function quando(?CarbonInterface $momento): string
    {
        return CarbonImmutable::instance($momento ?? now())->setTimezone((string) config('auditoria.fuso'))->format('d/m/Y \à\s H:i');
    }

    /**
     * @param  list<string>  $emails
     * @param  \Closure(): Mailable  $mensagem
     */
    private function enviar(array $emails, \Closure $mensagem, int $redeId): void
    {
        if ($emails === []) {
            return;
        }

        defer(function () use ($emails, $mensagem, $redeId): void {
            foreach ($emails as $email) {
                try {
                    Mail::to($email)->send($mensagem());
                } catch (\Throwable $e) {
                    Log::channel(config('seguranca.log_canal'))->error('Falha ao enviar e-mail do computador autorizado', [
                        'evento' => 'seguranca.computador_email_falhou',
                        'rede_id' => $redeId,
                        'excecao' => $e::class,
                    ]);
                }
            }
        }, always: true);
    }

    private function limparNome(?string $nome): ?string
    {
        $nome = Str::squish((string) $nome);

        return $nome === '' ? null : Str::limit($nome, 40, '');
    }

    /**
     * Trilha so com o nome digitado e o rotulo do navegador — nunca o token nem o hash.
     *
     * @param  array<string, mixed>  $extras
     */
    private function registrar(DescricaoAtividade $descricao, AutorizacaoDeComputador $linha, Usuario $dono, Usuario $autor, array $extras = []): void
    {
        activity('acessos')
            ->performedOn($dono)
            ->causedBy($autor)
            ->withProperties(['nome' => $linha->nome, 'navegador' => $linha->navegador] + $extras)
            ->log($descricao->value);
    }
}
