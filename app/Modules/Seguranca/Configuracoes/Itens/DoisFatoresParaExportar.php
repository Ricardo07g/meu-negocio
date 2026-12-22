<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Configuracoes\{ItemComModos, ItemDeSeguranca};
use App\Modules\Seguranca\Enums\{ModoExportacao, TipoAviso};
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use LogicException;

/** `redes.confirmacao_ligada` (ADR-0038): a barreira nas exportacoes le esta coluna (exportar.exige.2fa). */
final class DoisFatoresParaExportar implements ItemComModos, ItemDeSeguranca
{
    public function __construct(private readonly AvisosDeSeguranca $avisos) {}

    public function chave(): string
    {
        return 'dois_fatores_exportar';
    }

    public function nome(): string
    {
        return 'Verificação em duas etapas para exportar';
    }

    public function descricao(): string
    {
        return 'Exportar extratos e a auditoria passa a pedir o código do aplicativo; a senha deixa de bastar.';
    }

    public function icone(): string
    {
        return 'feather-download';
    }

    public function peso(): int
    {
        return 20;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    /** A explicacao de cada modo: sob o radio e na janela de escolher. */
    private const EXPLICACOES = [
        'janela' => 'Depois do código, a pessoa exporta à vontade por 15 minutos neste navegador.',
        'cada_download' => 'Todo download pede o código de novo. Mais seguro e mais trabalhoso.',
    ];

    private const DESLIGADO = 'Desligado: para exportar, o sistema pede a senha ou o código do aplicativo. A confirmação vale por 15 minutos neste navegador.';

    /** O efeito de cada modo com o item ligado (o (i) e a janela de ligar usam o mesmo texto). */
    private const LIGADO = [
        'janela' => 'Ligado — a cada 15 minutos: só o código do aplicativo, nunca a senha. Depois dele, a pessoa exporta à vontade por 15 minutos neste navegador.',
        'cada_download' => 'Ligado — a cada download: cada download pede um código novo do aplicativo. No extrato, o código é pedido na hora de baixar o arquivo; pedir a exportação não pede.',
    ];

    /** Os tres estados, para o (i). */
    public function oQueMuda(): array
    {
        return [self::DESLIGADO, ...array_values(self::LIGADO)];
    }

    public function oQueMudaAoLigar(Rede $rede): array
    {
        return [
            self::LIGADO[$this->modo($rede)] ?? self::LIGADO[ModoExportacao::Janela->value],
            'Dá para mudar em “Como pedir o código”.',
        ];
    }

    public function semIsso(): string
    {
        return 'Com a senha de alguém, dá para baixar o extrato financeiro e a lista de atividades da rede.';
    }

    public function comoFunciona(): string
    {
        return 'Vale para extrato de conta (planilha) e relatório de auditoria (planilha e PDF). Com o item ligado, quem não tem a verificação não exporta até configurar no Meu Perfil.';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->confirmacao_ligada;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ($this->sempreAtivo()) {
            throw new LogicException('Item sempre ativo não pode ser alterado.');
        }

        if ((bool) $rede->confirmacao_ligada === $ativo) {
            return;
        }

        // Fora do $fillable da Rede de proposito: politica de seguranca nao entra por mass-assignment.
        $rede->forceFill(['confirmacao_ligada' => $ativo])->save();

        activity('acessos')
            ->performedOn($rede)
            ->causedBy(auth()->user())
            ->log(($ativo ? DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar : DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar)->value);

        $this->avisos->avisarAdminsDaRede(
            (int) $rede->getKey(),
            TipoAviso::ExigenciaDoisFatoresExportarAlterada,
            excetoUsuarioId: auth()->id() ? (int) auth()->id() : null,
        );
    }

    public function modos(): array
    {
        $modos = [];
        foreach (ModoExportacao::cases() as $modo) {
            $modos[$modo->value] = $modo->rotulo();
        }

        return $modos;
    }

    public function modo(Rede $rede): string
    {
        return $rede->confirmacao_exportacao_modo->value;
    }

    public function definirModo(Rede $rede, string $modo): void
    {
        $novo = ModoExportacao::from($modo);
        $atual = $rede->confirmacao_exportacao_modo;

        if ($atual === $novo) {
            return;
        }

        // Fora do $fillable da Rede de proposito, como a propria exigencia.
        $rede->forceFill(['confirmacao_exportacao_modo' => $novo])->save();

        activity('acessos')
            ->performedOn($rede)
            ->causedBy(auth()->user())
            ->withProperties(['de' => $atual->value, 'para' => $novo->value])
            ->log(DescricaoAtividade::ModoDaExportacaoAlterado->value);

        $this->avisos->avisarAdminsDaRede(
            (int) $rede->getKey(),
            TipoAviso::ExigenciaDoisFatoresExportarAlterada,
            excetoUsuarioId: auth()->id() ? (int) auth()->id() : null,
        );
    }

    public function legendaDosModos(): string
    {
        return 'Como pedir o código';
    }

    public function explicacaoDoModo(string $modo): string
    {
        return self::EXPLICACOES[$modo] ?? '';
    }

    public function efeitoDoModo(string $modo): string
    {
        return $this->explicacaoDoModo($modo);
    }

    public function perguntaDoModo(string $modo): string
    {
        return $modo === ModoExportacao::CadaDownload->value
            ? 'Pedir o código a cada download?'
            : 'Pedir o código uma vez a cada 15 minutos?';
    }

    public function confirmacaoDoModo(string $modo): string
    {
        return sprintf('%s: agora o código é pedido assim: %s.', $this->nome(), mb_strtolower($this->modos()[$modo] ?? ''));
    }

    public function avisoDosModosDesligados(): string
    {
        return 'Ligue o item para escolher como o código é pedido.';
    }

    public function recusaDoModoInvalido(): string
    {
        return 'Escolha uma das opções de como o código é pedido.';
    }

    public function recusaDoItemDesligado(): string
    {
        return 'Ligue o item antes de escolher como o código é pedido.';
    }
}
