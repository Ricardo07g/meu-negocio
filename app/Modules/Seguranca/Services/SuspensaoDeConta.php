<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Suspensao de conta (GuardaBot parte 2, fase B). Quem decide suspender e o
 * chamador; aqui so se aplica: marca a conta e gira o remember_token (derruba o
 * "lembrar de mim"). As sessoes abertas caem na proxima requisicao, com qualquer
 * driver (`verificar.conta`), e a pessoa ve a mensagem no login. Apagar as sessoes
 * no banco faria essa requisicao chegar sem sessao: login sem explicacao nenhuma.
 *
 * Trilha (log `acessos`): a suspensao e do sistema (sem causer), com o motivo; a reativacao,
 * de quem reativou. As colunas `suspenso_em`/`motivo_suspensao` ficam fora do diff automatico.
 */
class SuspensaoDeConta
{
    public const MENSAGEM = 'Sua conta está suspensa por segurança. Fale com o administrador da sua rede.';

    /**
     * Devolve true so para a chamada que suspendeu de fato; false quando a conta ja estava
     * suspensa (idempotente) — inclusive se outra requisicao suspendeu no meio do caminho.
     */
    public function suspender(Usuario $usuario, string $motivo): bool
    {
        $marcas = [
            'suspenso_em' => now(),
            'motivo_suspensao' => $motivo,
            'remember_token' => Str::random(60),
        ];

        // Atomico: o banco decide quem chega primeiro (dois eventos altos ao mesmo tempo nao
        // avisam os Admins duas vezes). Update em massa, sem os eventos do model: o diff
        // automatico ignora estas colunas de qualquer jeito; a linha manual conta a historia.
        $suspendeu = Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->whereNull('suspenso_em')
            ->update($marcas) === 1;

        if (! $suspendeu) {
            return false;
        }

        // Mantem em dia a instancia de quem chamou (no ouvinte, uma consulta nova; na reativacao,
        // o model do controller).
        $usuario->forceFill($marcas)->syncOriginalAttributes(array_keys($marcas));

        // A protecao ja valeu: a trilha vem depois e uma falha dela nao desfaz a suspensao.
        $this->registrarNaTrilha(fn () => activity('acessos')
            ->performedOn($usuario)
            ->causedByAnonymous()
            ->withProperties(['motivo' => $motivo])
            ->log(DescricaoAtividade::ContaSuspensa->value));

        Log::channel(config('seguranca.log_canal'))->warning('Conta suspensa por segurança', [
            'evento' => 'seguranca.suspensao',
            'usuario_id' => $usuario->getKey(),
            'motivo' => $motivo,
        ]);

        return true;
    }

    /**
     * Consulta o banco, nao a instancia: o ouvinte suspende um usuario carregado de novo, e o
     * `$request->user()` da requisicao que disparou o evento continua com o estado antigo.
     */
    public function suspensaNoBanco(int|string $usuarioId): bool
    {
        return Usuario::withoutGlobalScopes()
            ->whereKey($usuarioId)
            ->whereNotNull('suspenso_em')
            ->exists();
    }

    /**
     * Devolve true so para a chamada que reativou de fato; conta que nao esta suspensa (ou que
     * outra requisicao reativou no meio do caminho) nao muda e nao deixa linha na trilha.
     */
    public function reativar(Usuario $usuario, Usuario $ator): bool
    {
        $marcas = ['suspenso_em' => null, 'motivo_suspensao' => null];

        $reativou = Usuario::withoutGlobalScopes()
            ->whereKey($usuario->getKey())
            ->whereNotNull('suspenso_em')
            ->update($marcas) === 1;

        if (! $reativou) {
            return false;
        }

        $usuario->forceFill($marcas)->syncOriginalAttributes(array_keys($marcas));

        $this->registrarNaTrilha(fn () => activity('acessos')
            ->performedOn($usuario)
            ->causedBy($ator)
            ->log(DescricaoAtividade::ContaReativada->value));

        Log::channel(config('seguranca.log_canal'))->info('Conta reativada', [
            'evento' => 'seguranca.reativacao',
            'usuario_id' => $usuario->getKey(),
            'ator_id' => $ator->getKey(),
        ]);

        return true;
    }

    /** A trilha nunca desfaz nem impede a acao de seguranca: falha e reportada. */
    private function registrarNaTrilha(\Closure $escrever): void
    {
        try {
            $escrever();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
