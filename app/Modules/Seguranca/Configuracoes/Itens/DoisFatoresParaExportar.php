<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Configuracoes\ItemDeSeguranca;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use App\Modules\Tenant\Models\Rede;
use LogicException;

/** `redes.exigir_2fa_exportar`: a barreira nas exportacoes le esta coluna (confirmar.identidade). */
final class DoisFatoresParaExportar implements ItemDeSeguranca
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
        return 30;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    public function oQueMuda(): array
    {
        return ['Quem tem a verificação digita o código ao exportar, como já acontece hoje. Quem não tem é levado a configurá-la antes de conseguir exportar.'];
    }

    public function semIsso(): string
    {
        return 'Com a senha de alguém, dá para baixar o extrato financeiro e a lista de atividades da rede.';
    }

    public function comoFunciona(): string
    {
        return 'Vale para todas as exportações: extrato de conta e relatório de auditoria (CSV, Excel e PDF).';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->exigir_2fa_exportar;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ($this->sempreAtivo()) {
            throw new LogicException('Item sempre ativo não pode ser alterado.');
        }

        if ((bool) $rede->exigir_2fa_exportar === $ativo) {
            return;
        }

        // Fora do $fillable da Rede de proposito: politica de seguranca nao entra por mass-assignment.
        $rede->forceFill(['exigir_2fa_exportar' => $ativo])->save();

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
}
