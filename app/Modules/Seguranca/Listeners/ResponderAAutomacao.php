<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Listeners;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, ConfirmacaoDeIdentidade, SuspensaoDeConta};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\{Cache, Log};
use Psr\Log\LoggerInterface;
use Ricardo07g\GuardaBot\{Contexto, Modo, NivelDeRisco};
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada, VerificacaoExigida, VolumeExcedido};

/**
 * Resposta em degraus aos eventos do GuardaBot (parte 2, fase B; spec 8.7). O pacote
 * detecta e emite; o app decide:
 *
 * - risco alto em usuario comum: suspende a conta e avisa os Admins da rede;
 * - risco alto em Admin: NUNCA suspende — exige a confirmacao de identidade nesta sessao
 *   e avisa os Admins da rede (ele incluso), no maximo uma vez por hora;
 * - evento de observacao, area logada fora do `ativo`, nivel abaixo do alto ou evento sem
 *   usuario: so registra.
 *
 * Registro: todo evento vai para o canal de log `seguranca`; o que nao e de observacao, de
 * nivel medio ou alto e com usuario, tambem vira a linha "automacao detectada" na trilha de
 * auditoria da rede dele (do sistema, com o nivel e so os NOMES dos motivos).
 *
 * Sincrono de proposito: a confirmacao exigida e gravada na sessao da requisicao que
 * disparou o evento. O envio dos e-mails ja sai da requisicao (AvisosDeSeguranca). Uma falha
 * de infraestrutura na acao (banco, cache, e-mail) e reportada e nunca derruba a requisicao
 * de quem estava navegando.
 *
 * "Admin" aqui e o Admin de SISTEMA (`ehAdminDoSistema`): um perfil de rede com o mesmo nome
 * nao escapa da suspensao.
 */
class ResponderAAutomacao
{
    public const MOTIVO_AUTOMACAO = 'automacao';

    public const MOTIVO_CONFIRMACAO_ESTOURADA = 'confirmacao_estourada';

    /** Janela de uma hora por motivo: o aviso da automacao nao silencia o do estouro, e vice-versa. */
    private const CHAVE_AVISO_AUTOMACAO = 'seguranca:aviso-alto:';

    private const CHAVE_AVISO_ESTOURO = 'seguranca:aviso-confirmacao-estourada:';

    /** Acima do limite duro TODA requisicao e recusada: no log, uma linha por pessoa por minuto. */
    private const CHAVE_LOG_RECUSA = 'seguranca:log-recusada:';

    public function __construct(
        private SuspensaoDeConta $suspensao,
        private AvisosDeSeguranca $avisos,
        private ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    public function aoDetectar(AutomacaoSuspeita $evento): void
    {
        $this->log()->info('GuardaBot: risco da sessão subiu', [
            'evento' => 'seguranca.automacao',
            'nivel' => $evento->nivel->value,
            'motivos' => array_keys($evento->motivos),
            'usuario_id' => $evento->contexto->usuarioId,
            'rota' => $evento->contexto->rota,
            'observacao' => $evento->observacao,
        ]);

        // Evento de observacao vai so para o log: nem trilha, nem acao.
        if ($evento->observacao
            || $evento->contexto->usuarioId === null
            || ! $evento->nivel->acimaDe(NivelDeRisco::Baixo)) {
            return;
        }

        try {
            $this->agirSobreAutomacao($evento, $evento->contexto->usuarioId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Estourar a confirmacao conta como evidencia forte (spec 8.8): mesma regra Admin x comum. */
    public function aoEstourarConfirmacao(ConfirmacaoDeIdentidadeEstourada $evento): void
    {
        if (! $this->areaLogadaAtiva()) {
            return;
        }

        try {
            $this->agirSobreEstouro($evento);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function agirSobreAutomacao(AutomacaoSuspeita $evento, int|string $usuarioId): void
    {
        $usuario = $this->usuario($usuarioId);

        if ($usuario === null) {
            return;
        }

        // Protecao primeiro; a trilha vem depois (finally) e nunca cancela a protecao.
        try {
            if ($this->areaLogadaAtiva() && $evento->nivel === NivelDeRisco::Alto) {
                $this->proteger($evento, $usuario);
            }
        } finally {
            $this->registrarNaTrilha($usuario, $evento);
        }
    }

    private function proteger(AutomacaoSuspeita $evento, Usuario $usuario): void
    {
        if ($usuario->ehAdminDoSistema()) {
            // So na sessao que subiu de nivel: outra sessao do mesmo Admin nao e marcada daqui.
            if ($this->eDaSessaoAtual($evento->contexto)) {
                $this->confirmacao->exigir(request());

                $this->log()->warning('Confirmação de identidade exigida por risco', [
                    'evento' => 'seguranca.confirmacao_exigida',
                    'usuario_id' => $usuario->getKey(),
                ]);
            }

            $this->avisarAutomacaoAlta($usuario, self::CHAVE_AVISO_AUTOMACAO);

            return;
        }

        $this->suspender($usuario, self::MOTIVO_AUTOMACAO);
    }

    private function agirSobreEstouro(ConfirmacaoDeIdentidadeEstourada $evento): void
    {
        $usuario = $this->usuario($evento->usuarioId);

        if ($usuario === null) {
            return;
        }

        // A sessao de quem estourou ja e encerrada pela tela de confirmacao: no Admin, so o aviso.
        if ($usuario->ehAdminDoSistema()) {
            $this->avisarAutomacaoAlta($usuario, self::CHAVE_AVISO_ESTOURO);

            return;
        }

        $this->suspender($usuario, self::MOTIVO_CONFIRMACAO_ESTOURADA);
    }

    /** `VolumeExcedido`, `VerificacaoExigida` e `RequisicaoRecusada`: so registro. */
    public function registrar(object $evento): void
    {
        if ($evento instanceof RequisicaoRecusada && ! Cache::add($this->chaveDaRecusa($evento->contexto), 1, 60)) {
            return;
        }

        $dados = match (true) {
            $evento instanceof VolumeExcedido => [
                'evento' => 'seguranca.volume_excedido',
                'balde' => $evento->balde,
                'contagem' => $evento->contagem,
                'limite' => $evento->limite,
                'janela' => $evento->janela,
                'nivel' => $evento->nivel->value,
                'observacao' => $evento->observacao,
                ...$this->contexto($evento->contexto),
            ],
            $evento instanceof VerificacaoExigida => [
                'evento' => 'seguranca.verificacao_exigida',
                'nivel' => $evento->nivel->value,
                'origem' => $evento->origem,
                'motivos' => array_keys($evento->motivos),
                ...$this->contexto($evento->contexto),
            ],
            $evento instanceof RequisicaoRecusada => [
                'evento' => 'seguranca.requisicao_recusada',
                'motivos' => array_keys($evento->motivos),
                ...$this->contexto($evento->contexto),
            ],
            default => null,
        };

        if ($dados !== null) {
            $this->log()->info('GuardaBot: '.class_basename($evento), $dados);
        }
    }

    /** Linha do sistema na trilha da rede do usuario: so o nivel e os nomes dos motivos. */
    private function registrarNaTrilha(Usuario $usuario, AutomacaoSuspeita $evento): void
    {
        try {
            activity('acessos')
                ->performedOn($usuario)
                ->causedByAnonymous()
                ->withProperties([
                    'nivel' => $evento->nivel->value,
                    'motivos' => array_map('strval', array_keys($evento->motivos)),
                ])
                ->log(DescricaoAtividade::AutomacaoDetectada->value);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function suspender(Usuario $usuario, string $motivo): void
    {
        // Ja suspenso: nao avisa de novo.
        if (! $this->suspensao->suspender($usuario, $motivo)) {
            return;
        }

        // O link vai num botao do e-mail: so dado do servidor, nunca entrada da requisicao.
        $this->avisos->avisarAdminsDaRede((int) $usuario->rede_id, TipoAviso::UsuarioSuspenso, [
            'usuario' => (string) $usuario->nome,
            'link' => route('usuarios.edit', $usuario),
        ]);
    }

    private function avisarAutomacaoAlta(Usuario $usuario, string $chave): void
    {
        if (! Cache::add($chave.$usuario->getKey(), 1, 3600)) {
            return;
        }

        $this->avisos->avisarAdminsDaRede((int) $usuario->rede_id, TipoAviso::AutomacaoAlta, [
            'usuario' => (string) $usuario->nome,
        ]);
    }

    /**
     * Sem global scope de proposito: o ouvinte pode rodar fora do contexto da rede do
     * usuario. A rede usada a seguir (avisos) e a do proprio usuario carregado.
     */
    private function usuario(int|string $id): ?Usuario
    {
        return Usuario::withoutGlobalScopes()
            ->whereKey($id)
            ->whereNull('deleted_at')
            ->first();
    }

    /** Por usuario; sem usuario, pela sessao (hash); sem nenhum dos dois, um balde so. */
    private function chaveDaRecusa(Contexto $contexto): string
    {
        return self::CHAVE_LOG_RECUSA.match (true) {
            $contexto->usuarioId !== null => 'u:'.$contexto->usuarioId,
            $contexto->sessao !== null => 's:'.$contexto->sessao,
            default => 'anonima',
        };
    }

    private function eDaSessaoAtual(Contexto $contexto): bool
    {
        $atual = Contexto::de(request())->sessao;

        return $atual !== null && $contexto->sessao !== null && hash_equals($atual, $contexto->sessao);
    }

    private function areaLogadaAtiva(): bool
    {
        return Modo::de('area_logada.modo') === Modo::Ativo;
    }

    /** @return array{usuario_id: int|string|null, rota: string} */
    private function contexto(Contexto $contexto): array
    {
        return ['usuario_id' => $contexto->usuarioId, 'rota' => $contexto->rota];
    }

    private function log(): LoggerInterface
    {
        return Log::channel(config('seguranca.log_canal'));
    }
}
