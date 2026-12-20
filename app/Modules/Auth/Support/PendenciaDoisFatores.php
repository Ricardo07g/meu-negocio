<?php

declare(strict_types=1);

namespace App\Modules\Auth\Support;

use App\Modules\Usuario\Models\Usuario;
use Illuminate\Contracts\Session\Session;

/**
 * Pendencia do login em duas etapas (ADR-0022): a senha ja foi conferida, mas a
 * sessao ainda NAO esta autenticada. Vive so na sessao, com prazo e com teto
 * de erros — o throttle de rota e por IP, e trocar de IP renovaria as tentativas;
 * este teto e da pendencia, entao estourou, volta ao login (e ao Turnstile).
 */
class PendenciaDoisFatores
{
    private const CHAVE = 'login.dois_fatores';

    public const MINUTOS_PARA_RESPONDER = 5;

    public const MAXIMO_DE_ERROS = 5;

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

    /** Conta um erro; devolve false quando o teto estourou e a pendencia caiu. */
    public function registrarErro(): bool
    {
        $pendencia = (array) $this->sessao->get(self::CHAVE, []);
        $erros = (int) ($pendencia['erros'] ?? 0) + 1;

        if ($erros >= self::MAXIMO_DE_ERROS) {
            $this->descartar();

            return false;
        }

        $this->sessao->put(self::CHAVE.'.erros', $erros);

        return true;
    }

    /** Tentativas que ainda restam nesta pendencia (5 enquanto nao houve erro). */
    public function errosRestantes(): int
    {
        $pendencia = $this->sessao->get(self::CHAVE);
        $erros = is_array($pendencia) ? (int) ($pendencia['erros'] ?? 0) : 0;

        return max(0, self::MAXIMO_DE_ERROS - $erros);
    }

    public function descartar(): void
    {
        $this->sessao->forget(self::CHAVE);
    }
}
