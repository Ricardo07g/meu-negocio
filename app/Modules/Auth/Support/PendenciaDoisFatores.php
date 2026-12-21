<?php

declare(strict_types=1);

namespace App\Modules\Auth\Support;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pendencia do login em duas etapas (ADR-0022): a senha ja foi conferida, mas a
 * sessao ainda NAO esta autenticada. Vive so na sessao, com prazo e com teto
 * de erros — o throttle de rota e por IP, e trocar de IP renovaria as tentativas;
 * este teto e da pendencia, entao estourou, volta ao login (e ao Turnstile).
 *
 * Os erros do codigo tambem contam por CONTA (ADR-0031): 5 em 10 minutos, somando
 * as pendencias (outro login, outro navegador). O 5o erro de qualquer um dos dois
 * encerra a pendencia; quem chama bloqueia a conta. Um acerto zera os dois.
 */
class PendenciaDoisFatores
{
    private const CHAVE = 'login.dois_fatores';

    public const MINUTOS_PARA_RESPONDER = 5;

    public const MAXIMO_DE_ERROS = 5;

    /** Janela do contador por conta: 5 erros em 10 minutos, como o da confirmacao. */
    public const SEGUNDOS_DOS_ERROS_DA_CONTA = 600;

    public function __construct(
        private Session $sessao,
    ) {}

    public function registrar(Usuario $usuario): void
    {
        $this->sessao->put(self::CHAVE, [
            'id' => $usuario->getKey(),
            'expira' => now()->addMinutes(self::MINUTOS_PARA_RESPONDER)->getTimestamp(),
            'erros' => 0,
        ]);
    }

    /**
     * Id do login pendente, so pela sessao (sem banco nem checagem de estado): serve de chave
     * para o limite de tentativas do desafio, que roda antes do controller.
     */
    public function idPendente(): ?int
    {
        $pendencia = $this->sessao->get(self::CHAVE);
        $id = is_array($pendencia) ? ($pendencia['id'] ?? null) : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /**
     * Usuario da pendencia valida: dentro do prazo, ainda ativo, nao suspenso, nao bloqueado por
     * erros no codigo (o bloqueio e da conta: a pendencia aberta antes dele, em outro navegador,
     * nao recebe codigo nenhum) e com 2FA ainda ligado (o Admin pode ter redefinido no meio do caminho).
     */
    public function usuario(): ?Usuario
    {
        $pendencia = $this->sessao->get(self::CHAVE);

        if (! is_array($pendencia) || ($pendencia['expira'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        $usuario = Usuario::find($pendencia['id'] ?? null);

        return ($usuario !== null && $usuario->ativo && ! $usuario->estaSuspenso() && ! $usuario->estaBloqueado() && $usuario->temDoisFatoresAtivo())
            ? $usuario
            : null;
    }

    /** Chave do contador de erros do codigo no login por conta (nao por pendencia nem por IP). */
    public static function chaveDosErrosDaConta(Usuario $usuario): string
    {
        return 'login-dois-fatores-erros:'.$usuario->getKey();
    }

    /**
     * Conta um erro na pendencia e na conta; devolve false quando um dos dois tetos estourou e a
     * pendencia caiu (quem chama bloqueia a conta).
     */
    public function registrarErro(Usuario $usuario): bool
    {
        $errosDaConta = RateLimiter::hit(self::chaveDosErrosDaConta($usuario), self::SEGUNDOS_DOS_ERROS_DA_CONTA);
        $pendencia = (array) $this->sessao->get(self::CHAVE, []);
        $erros = (int) ($pendencia['erros'] ?? 0) + 1;

        if ($erros >= self::MAXIMO_DE_ERROS || $errosDaConta >= self::MAXIMO_DE_ERROS) {
            $this->descartar();

            return false;
        }

        $this->sessao->put(self::CHAVE.'.erros', $erros);

        return true;
    }

    /** Acerto: a pendencia termina e o contador da conta zera. */
    public function concluir(Usuario $usuario): void
    {
        RateLimiter::clear(self::chaveDosErrosDaConta($usuario));
        $this->descartar();
    }

    /**
     * Tentativas que ainda restam: o menor entre a pendencia e a conta (5 enquanto nao houve
     * erro em nenhum dos dois).
     */
    public function errosRestantes(Usuario $usuario): int
    {
        $pendencia = $this->sessao->get(self::CHAVE);
        $erros = is_array($pendencia) ? (int) ($pendencia['erros'] ?? 0) : 0;
        $errosDaConta = RateLimiter::attempts(self::chaveDosErrosDaConta($usuario));

        return max(0, self::MAXIMO_DE_ERROS - max($erros, $errosDaConta));
    }

    public function descartar(): void
    {
        $this->sessao->forget(self::CHAVE);
    }
}
