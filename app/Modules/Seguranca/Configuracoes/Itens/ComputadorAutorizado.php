<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Configuracoes\{ItemComAlertaDosModos, ItemComConfirmacaoPropria, ItemComModos, ItemDeSeguranca, ItemOpcional};
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, ComputadorAutorizado as Regra};
use App\Modules\Tenant\Models\Rede;
use App\Modules\Usuario\Models\Usuario;
use LogicException;

/**
 * `redes.computador_autorizado` + `computador_autorizado_meses` (ADR-0035, spec 2026-12-22, 8.7): a
 * equipe so usa o sistema nos computadores que um Admin aprovou. **Fora da nota** (decisao do dono):
 * nao faz sentido para todo negocio. A regra mora em `Services\ComputadorAutorizado`; a barreira, no
 * `exigir.computador.autorizado`.
 *
 * Ligar e mudar o prazo autorizam o navegador de quem mudou (senao o Admin se trancaria do lado de
 * fora). Mudar o prazo cancela TODAS as autorizacoes valendo da rede: cada pessoa pede de novo.
 */
final class ComputadorAutorizado implements ItemComAlertaDosModos, ItemComConfirmacaoPropria, ItemComModos, ItemDeSeguranca, ItemOpcional
{
    /** Prazos aceitos, em meses (o valor do modo e o numero em texto). */
    public const PRAZOS = [1, 3, 6, 12];

    public function __construct(
        private readonly AvisosDeSeguranca $avisos,
        private readonly Regra $regra,
    ) {}

    public function chave(): string
    {
        return 'computador_autorizado';
    }

    public function nome(): string
    {
        return 'Acesso só por computador autorizado';
    }

    public function descricao(): string
    {
        return 'A equipe só usa o sistema nos computadores que um Admin aprovou. Num computador novo, a pessoa pede autorização e espera a aprovação.';
    }

    public function icone(): string
    {
        return 'feather-monitor';
    }

    public function peso(): int
    {
        return 0;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    public function oQueMuda(): array
    {
        return [
            'Num computador ainda não aprovado, a pessoa vê uma tela de espera em vez do sistema.',
            'Os Admins recebem o pedido por e-mail e no sino do sistema, e aprovam ou recusam.',
            'Vencido o prazo, a pessoa pede de novo naquele computador.',
        ];
    }

    public function oQueMudaAoLigar(Rede $rede): array
    {
        return [
            'A partir de agora, cada pessoa da equipe precisa de aprovação para usar o sistema num computador novo.',
            'Este computador fica autorizado para você.',
            'Se ligar em horário de atendimento, a equipe vai parar no próximo clique até você aprovar.',
            sprintf('Cada aprovação vale por %s. Dá para mudar em “A autorização vale por”.', $this->rotulo((int) $this->modo($rede))),
        ];
    }

    public function semIsso(): string
    {
        return 'Quem tem login entra de qualquer lugar: de casa, do celular ou do computador de outra pessoa.';
    }

    public function comoFunciona(): string
    {
        return 'Cada aprovação vale para uma pessoa num navegador. Outro navegador, janela anônima ou limpar os dados do navegador pedem nova aprovação. Admin aprova o próprio computador por um link no e-mail.';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->computador_autorizado;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ((bool) $rede->computador_autorizado === $ativo) {
            return;
        }

        // Fora do $fillable da Rede de proposito: politica de seguranca nao entra por mass-assignment.
        // Desligar nao apaga nada: as autorizacoes voltam a valer se ligar de novo (dentro do prazo).
        $rede->forceFill(['computador_autorizado' => $ativo])->save();

        if ($ativo) {
            $this->autorizarQuemMudou();
        } else {
            $this->regra->encerrarPedidosAoDesligar((int) $rede->getKey());
        }

        $registro = activity('acessos')->performedOn($rede)->causedBy(auth()->user());

        if ($ativo) {
            $registro->withProperties(['meses' => (int) $rede->computador_autorizado_meses])
                ->log(DescricaoAtividade::RedePassouAExigirComputadorAutorizado->value);
        } else {
            $registro->log(DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado->value);
        }

        $this->avisarOsOutrosAdmins($rede);
    }

    /**
     * Saida de emergencia (`seguranca:desligar-computador-autorizado`): sem usuario logado, a linha
     * da trilha sai sem causador — o narrador a atribui ao suporte — e leva o motivo e o operador.
     * Avisa TODOS os Admins da rede.
     */
    public function desligarPeloSuporte(Rede $rede, string $motivo, string $operador): void
    {
        if (! $this->ativo($rede)) {
            return;
        }

        $rede->forceFill(['computador_autorizado' => false])->save();
        $this->regra->encerrarPedidosAoDesligar((int) $rede->getKey());

        activity('acessos')
            ->performedOn($rede)
            ->causedByAnonymous()
            ->withProperties(['motivo' => $motivo, 'operador' => $operador])
            ->log(DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado->value);

        $this->avisos->avisarAdminsDaRede((int) $rede->getKey(), TipoAviso::ComputadorAutorizadoAlterado);
    }

    public function confirmacaoAoDefinir(bool $ativo, bool $mudou): string
    {
        if (! $mudou) {
            return sprintf('%s já estava %s.', $this->nome(), $ativo ? 'ligado' : 'desligado');
        }

        return $ativo
            ? $this->nome().' ligado. Este computador ficou autorizado para você.'
            : $this->nome().' desligado: a equipe volta a entrar de qualquer computador.';
    }

    public function modos(): array
    {
        $modos = [];
        foreach (self::PRAZOS as $meses) {
            $modos[(string) $meses] = $this->rotulo($meses);
        }

        return $modos;
    }

    public function modo(Rede $rede): string
    {
        return (string) $rede->computador_autorizado_meses;
    }

    public function definirModo(Rede $rede, string $modo): void
    {
        $novo = (int) $modo;
        $atual = (int) $rede->computador_autorizado_meses;

        if (! in_array($novo, self::PRAZOS, true)) {
            throw new LogicException("Prazo fora da lista: {$modo}.");
        }

        if ($atual === $novo) {
            return;
        }

        // Ordem: cancela as valendo, grava o prazo novo e so entao reautoriza quem mudou (a linha
        // nova le o prazo do banco).
        $canceladas = $this->regra->encerrarTodasPorPrazo($rede);
        $rede->forceFill(['computador_autorizado_meses' => $novo])->save();
        $this->autorizarQuemMudou();

        activity('acessos')
            ->performedOn($rede)
            ->causedBy(auth()->user())
            ->withProperties(['de' => $atual, 'para' => $novo, 'canceladas' => $canceladas])
            ->log(DescricaoAtividade::PrazoDoComputadorAutorizadoAlterado->value);

        $this->avisarOsOutrosAdmins($rede);
    }

    public function legendaDosModos(): string
    {
        return 'A autorização vale por';
    }

    public function explicacaoDoModo(string $modo): string
    {
        return '';
    }

    public function efeitoDoModo(string $modo): string
    {
        return sprintf('Daqui para a frente, cada aprovação vale por %s. Este computador continua autorizado para você.', $this->rotulo((int) $modo));
    }

    public function perguntaDoModo(string $modo): string
    {
        return sprintf('Autorização valer por %s?', $this->rotulo((int) $modo));
    }

    public function confirmacaoDoModo(string $modo): string
    {
        return sprintf('%s: agora cada aprovação vale por %s. As autorizações anteriores foram canceladas.', $this->nome(), $this->rotulo((int) $modo));
    }

    public function avisoDosModosDesligados(): string
    {
        return 'Ligue o item para escolher o prazo.';
    }

    public function recusaDoModoInvalido(): string
    {
        return 'Escolha um dos prazos da lista.';
    }

    public function recusaDoItemDesligado(): string
    {
        return 'Ligue o item antes de escolher o prazo.';
    }

    public function avisoDosModos(Rede $rede): ?string
    {
        if (! $this->ativo($rede)) {
            return null;
        }

        return sprintf(
            'Cada pessoa, inclusive você em outros computadores, vai precisar pedir autorização de novo no próximo acesso. %s',
            $this->hojeValendo($this->regra->validasDaRede($rede)),
        );
    }

    public function alertaDoModo(Rede $rede, string $modo): ?string
    {
        if (! $this->ativo($rede) || $modo === $this->modo($rede)) {
            return null;
        }

        $validas = $this->regra->validasDaRede($rede);
        $cancela = match ($validas) {
            0 => 'Nenhuma autorização está valendo agora.',
            1 => 'A autorização de hoje será cancelada agora.',
            default => "As {$validas} autorizações de hoje serão canceladas agora.",
        };

        return $cancela.' Toda a equipe vai ver a tela de pedido no próximo acesso e precisa de uma nova aprovação. Faça isso fora do horário de atendimento.';
    }

    public function botaoDoModo(string $modo): string
    {
        return 'Mudar e cancelar autorizações';
    }

    /** "1 mes", "3 meses", "1 ano". */
    private function rotulo(int $meses): string
    {
        return match (true) {
            $meses === 12 => '1 ano',
            $meses === 1 => '1 mês',
            default => "{$meses} meses",
        };
    }

    private function hojeValendo(int $validas): string
    {
        return match ($validas) {
            0 => 'Hoje nenhuma autorização está valendo.',
            1 => 'Hoje há 1 autorização valendo.',
            default => "Hoje são {$validas} autorizações valendo.",
        };
    }

    /**
     * O navegador de quem ligou ou mudou o prazo fica autorizado (forma "ao ligar"). Fora de uma
     * requisicao (comando, job) nao ha navegador: nada a autorizar.
     */
    private function autorizarQuemMudou(): void
    {
        $autor = auth()->user();

        if ($autor instanceof Usuario) {
            $this->regra->autorizarNavegadorDoAdmin($autor, request());
        }
    }

    private function avisarOsOutrosAdmins(Rede $rede): void
    {
        $this->avisos->avisarAdminsDaRede(
            (int) $rede->getKey(),
            TipoAviso::ComputadorAutorizadoAlterado,
            excetoUsuarioId: auth()->id() ? (int) auth()->id() : null,
        );
    }
}
