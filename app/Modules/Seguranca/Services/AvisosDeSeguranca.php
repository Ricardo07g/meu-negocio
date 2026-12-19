<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Usuario\Models\Usuario;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\{Log, Mail, RateLimiter};

/**
 * Avisos de seguranca por e-mail (GuardaBot parte 2, fase B). Os destinatarios
 * sao calculados na hora; o envio acontece depois da resposta (defer) e uma
 * falha de e-mail e registrada, nunca derruba a acao. Um teto por rede/usuario
 * evita enxurrada: passado o limite sai um unico resumo e o resto e retido.
 */
class AvisosDeSeguranca
{
    /** @param array{usuario?: string, quando?: string, link?: string} $detalhes */
    public function avisarAdminsDaRede(int $redeId, TipoAviso $tipo, array $detalhes = [], ?int $excetoUsuarioId = null): void
    {
        $emails = Usuario::withoutGlobalScopes()
            ->where('rede_id', $redeId)
            ->where('ativo', true)
            ->whereNull('suspenso_em')
            ->whereNull('deleted_at')
            ->when($excetoUsuarioId, fn ($q) => $q->where('id', '!=', $excetoUsuarioId))
            // So o Admin de sistema: um perfil de rede com o mesmo nome nunca recebe.
            ->adminsDoSistema()
            ->pluck('email')
            ->all();

        $this->despachar("avisos-seguranca:rede:{$redeId}", $redeId, $tipo, $detalhes, $emails);
    }

    /**
     * @param  array{usuario?: string, quando?: string, link?: string}  $detalhes
     * @param  string|null  $emailExtra  endereco antigo, no caso do EmailAlterado
     */
    public function avisarUsuario(Usuario $usuario, TipoAviso $tipo, array $detalhes = [], ?string $emailExtra = null): void
    {
        $emails = array_values(array_unique(array_filter([$usuario->email, $emailExtra])));

        $this->despachar("avisos-seguranca:usuario:{$usuario->getKey()}", (int) $usuario->rede_id, $tipo, $detalhes, $emails);
    }

    /**
     * @param  array{usuario?: string, quando?: string, link?: string}  $detalhes
     * @param  list<string>  $emails
     */
    private function despachar(string $chave, int $redeId, TipoAviso $tipo, array $detalhes, array $emails): void
    {
        if ($emails === []) {
            return;
        }

        $teto = (int) config('seguranca.avisos.teto', 10);
        $janela = (int) config('seguranca.avisos.janela_minutos', 60) * 60;

        $tentativas = RateLimiter::hit($chave, $janela);

        if ($tentativas > $teto + 1) {
            Log::channel(config('seguranca.log_canal'))->info('Aviso de segurança retido pelo teto', [
                'evento' => 'seguranca.aviso_retido',
                'tipo' => $tipo->value,
                'rede_id' => $redeId,
            ]);

            return;
        }

        $detalhes = $this->detalhesCompletos($detalhes);

        if ($tentativas === $teto + 1) {
            $tipo = TipoAviso::Resumo;
            $detalhes = ['quando' => $detalhes['quando'], 'link' => $detalhes['link'], 'retido_ate' => now($this->fuso())->addSeconds(RateLimiter::availableIn($chave))->format('H:i')];
        }

        defer(function () use ($emails, $tipo, $detalhes, $redeId): void {
            foreach ($emails as $email) {
                try {
                    Mail::to($email)->send(new AvisoDeSegurancaMailable($tipo, $detalhes));
                } catch (\Throwable $e) {
                    Log::channel(config('seguranca.log_canal'))->error('Falha ao enviar aviso de segurança', [
                        'evento' => 'seguranca.aviso_falhou',
                        'tipo' => $tipo->value,
                        'rede_id' => $redeId,
                        'excecao' => $e::class,
                    ]);
                }
            }
        }, always: true);
    }

    /** O app roda em UTC; os horarios do aviso saem no fuso de exibicao (o mesmo da tela e da trilha). */
    private function fuso(): string
    {
        return (string) config('auditoria.fuso');
    }

    /**
     * @param  array{usuario?: string, quando?: string, link?: string}  $detalhes
     * @return array{usuario?: string, quando: string, link: string}
     */
    private function detalhesCompletos(array $detalhes): array
    {
        $completos = [
            'quando' => $detalhes['quando'] ?? now($this->fuso())->format('d/m/Y H:i'),
            'link' => $detalhes['link'] ?? route('dashboard'),
        ];

        if (isset($detalhes['usuario'])) {
            $completos['usuario'] = $detalhes['usuario'];
        }

        return $completos;
    }
}
