<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Configuracoes\{ItemComModos, ItemDeSeguranca};
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, TrocaDeSenha};
use App\Modules\Tenant\Models\Rede;
use LogicException;

/**
 * `redes.troca_senha_periodica` + `troca_senha_dias` (spec 2026-12-21, 8.5): a senha de cada
 * pessoa vence N dias depois da ultima troca. Ligar e mudar o periodo regravam
 * `troca_senha_desde` — todos ganham o prazo inteiro a partir dali (ninguem e barrado pela propria
 * mudanca). A regra de quem precisa trocar mora em `TrocaDeSenha`; a barreira, no
 * `exigir.troca.senha`.
 */
final class TrocaDeSenhaPeriodica implements ItemComModos, ItemDeSeguranca
{
    /** Periodos aceitos, em dias (o valor do modo e o numero em texto). */
    public const PERIODOS = [30, 45, 60, 90];

    public function __construct(private readonly AvisosDeSeguranca $avisos) {}

    public function chave(): string
    {
        return 'troca_senha_periodica';
    }

    public function nome(): string
    {
        return 'Troca de senha periódica';
    }

    public function descricao(): string
    {
        return 'Toda a equipe, inclusive o Admin, cria uma senha nova a cada período. Quem passar do prazo troca no próximo acesso.';
    }

    public function icone(): string
    {
        return 'feather-refresh-cw';
    }

    public function peso(): int
    {
        return 10;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    public function oQueMuda(): array
    {
        return [
            'Cada pessoa cria uma senha nova a cada período escolhido; o prazo conta da última troca dela.',
            sprintf('Avisamos %d dias antes, numa faixa no topo do sistema, sem atrapalhar o trabalho.', TrocaDeSenha::DIAS_DE_AVISO),
            'Vencido o prazo, o sistema pede a senha nova assim que a pessoa entra.',
        ];
    }

    public function oQueMudaAoLigar(Rede $rede): array
    {
        return [
            $this->efeitoDoModo($this->modo($rede)),
            'Dá para mudar em “Pedir senha nova a cada”.',
        ];
    }

    public function semIsso(): string
    {
        return 'Uma senha que vazou sem ninguém perceber continua valendo para sempre.';
    }

    public function comoFunciona(): string
    {
        return 'Ao ligar ou mudar o período, todos ganham o prazo inteiro a partir do dia da mudança: ninguém é barrado no mesmo dia. Quem troca a senha antes do prazo começa a contar de novo.';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->troca_senha_periodica;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ((bool) $rede->troca_senha_periodica === $ativo) {
            return;
        }

        // Fora do $fillable da Rede de proposito: politica de seguranca nao entra por mass-assignment.
        $rede->forceFill([
            'troca_senha_periodica' => $ativo,
            // Ligar da a todos o prazo inteiro a partir de agora; desligar mantem a referencia.
            'troca_senha_desde' => $ativo ? now() : $rede->troca_senha_desde,
        ])->save();

        $registro = activity('acessos')->performedOn($rede)->causedBy(auth()->user());

        if ($ativo) {
            $registro->withProperties(['dias' => (int) $rede->troca_senha_dias])
                ->log(DescricaoAtividade::RedePassouAExigirTrocaDeSenhaPeriodica->value);
        } else {
            $registro->log(DescricaoAtividade::RedeDeixouDeExigirTrocaDeSenhaPeriodica->value);
        }

        $this->avisarOsOutrosAdmins($rede);
    }

    public function modos(): array
    {
        $modos = [];
        foreach (self::PERIODOS as $dias) {
            $modos[(string) $dias] = "{$dias} dias";
        }

        return $modos;
    }

    public function modo(Rede $rede): string
    {
        return (string) $rede->troca_senha_dias;
    }

    public function definirModo(Rede $rede, string $modo): void
    {
        $novo = (int) $modo;
        $atual = (int) $rede->troca_senha_dias;

        if (! in_array($novo, self::PERIODOS, true)) {
            throw new LogicException("Período fora da lista: {$modo}.");
        }

        if ($atual === $novo) {
            return;
        }

        // Mudar o periodo tambem regrava o `desde`: reduzir de 90 para 30 nao barra ninguem no ato.
        $rede->forceFill(['troca_senha_dias' => $novo, 'troca_senha_desde' => now()])->save();

        activity('acessos')
            ->performedOn($rede)
            ->causedBy(auth()->user())
            ->withProperties(['de' => $atual, 'para' => $novo])
            ->log(DescricaoAtividade::PeriodoDaTrocaDeSenhaAlterado->value);

        $this->avisarOsOutrosAdmins($rede);
    }

    public function legendaDosModos(): string
    {
        return 'Pedir senha nova a cada';
    }

    public function explicacaoDoModo(string $modo): string
    {
        return '';
    }

    public function efeitoDoModo(string $modo): string
    {
        return sprintf(
            'A partir de hoje, cada pessoa tem %d dias até precisar criar uma senha nova. Avisamos %d dias antes.',
            (int) $modo,
            TrocaDeSenha::DIAS_DE_AVISO,
        );
    }

    public function perguntaDoModo(string $modo): string
    {
        return sprintf('Pedir senha nova a cada %d dias?', (int) $modo);
    }

    public function confirmacaoDoModo(string $modo): string
    {
        return sprintf('%s: agora a senha vale por %d dias.', $this->nome(), (int) $modo);
    }

    public function avisoDosModosDesligados(): string
    {
        return 'Ligue o item para escolher o período.';
    }

    public function recusaDoModoInvalido(): string
    {
        return 'Escolha um dos períodos da lista.';
    }

    public function recusaDoItemDesligado(): string
    {
        return 'Ligue o item antes de escolher o período.';
    }

    private function avisarOsOutrosAdmins(Rede $rede): void
    {
        $this->avisos->avisarAdminsDaRede(
            (int) $rede->getKey(),
            TipoAviso::TrocaDeSenhaPeriodicaAlterada,
            excetoUsuarioId: auth()->id() ? (int) auth()->id() : null,
        );
    }
}
