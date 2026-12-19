<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria, TipoPontoDeAtencao};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * O recorte da auditoria que a tela, a planilha e o PDF compartilham: os filtros (pessoa,
 * unidade, categoria, modulo) e o "hoje" do fuso da auditoria. Pessoa e unidade so valem se
 * forem da rede de quem consulta. Cada request filho acrescenta o proprio periodo e decide
 * quem pode (`authorize`) — autorizar vem antes de validar: quem nao pode recebe 403 sem
 * descobrir se um id existe.
 *
 * Recorte invalido numa visita (GET HTML; JSON responde 422) volta para a ultima tela da
 * auditoria aberta com sucesso.
 */
abstract class RecorteAuditoriaRequest extends FormRequest
{
    /** Chave da sessao com a ultima tela da auditoria renderizada com sucesso. */
    public const ULTIMA_TELA = 'auditoria.ultima_tela';

    abstract public function authorize(): bool;

    public function rules(): array
    {
        $redeId = $this->user()?->rede_id;

        return [
            'pessoa' => ['nullable', 'integer', $this->daRede('usuarios', $redeId)],
            'unidade' => ['nullable', 'integer', $this->daRede('empresas', $redeId)],
            'categoria' => ['nullable', Rule::enum(CategoriaAuditoria::class)],
            'modulo' => ['nullable', Rule::enum(ModuloAuditoria::class)],
            'ponto' => ['nullable', Rule::enum(TipoPontoDeAtencao::class)],
            'atencao' => ['nullable', 'in:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'pessoa.exists' => 'Pessoa inválida ou fora da sua rede.',
            'unidade.exists' => 'Unidade inválida ou fora da sua rede.',
            'categoria.enum' => 'Categoria inválida.',
            'modulo.enum' => 'Módulo inválido.',
            'ponto.enum' => 'Ponto de atenção inválido.',
            'atencao.in' => 'Filtro de atenção inválido.',
        ];
    }

    public function filtros(): FiltrosAuditoria
    {
        return new FiltrosAuditoria(
            pessoa: $this->inteiro('pessoa'),
            unidade: $this->inteiro('unidade'),
            categoria: CategoriaAuditoria::tryFrom((string) $this->validated('categoria')),
            modulo: ModuloAuditoria::tryFrom((string) $this->validated('modulo')),
            ponto: TipoPontoDeAtencao::tryFrom((string) $this->validated('ponto')),
            soAtencao: $this->validated('atencao') !== null && (string) $this->validated('atencao') === '1',
        );
    }

    /** "Hoje" e o de Sao Paulo: as 22h locais o UTC ja virou o dia, e amanha segue futuro. */
    public function hoje(): string
    {
        return CarbonImmutable::now((string) config('auditoria.fuso'))->toDateString();
    }

    /**
     * Recorte invalido numa visita (GET HTML; JSON responde 422): volta para a ULTIMA tela da
     * auditoria que abriu de verdade (gravada pelo controller a cada tela renderizada) — com os
     * filtros validos dela — e o erro na sessao. Sem tela aberta antes, cai no dia de hoje sem
     * filtros: o erro e da auditoria e deve aparecer nela.
     *
     * Nunca a URL "anterior" da sessao: ela pode ser outro endereco invalido (um pedido JSON
     * recusado tambem fica como anterior), e as duas se redirecionariam sem fim. Nem o proprio
     * endereco invalido.
     */
    protected function getRedirectUrl(): string
    {
        $tela = route('auditoria.index');
        $ultima = $this->hasSession() ? $this->session()->get(self::ULTIMA_TELA) : null;

        $daTela = is_string($ultima) && ($ultima === $tela || str_starts_with($ultima, $tela.'?'));

        return $daTela && $ultima !== $this->fullUrl() ? $ultima : $tela;
    }

    /** Uma data `Y-m-d` validada, ou null. */
    protected function dataValidada(string $campo): ?string
    {
        $valor = $this->validated($campo);

        return is_string($valor) && $valor !== '' ? $valor : null;
    }

    /** Registro da rede de quem consulta. Sem rede, fecha: nenhum id e aceito. */
    private function daRede(string $tabela, mixed $redeId): Exists
    {
        return Rule::exists($tabela, 'id')->where('rede_id', $redeId ?: 0);
    }

    private function inteiro(string $campo): ?int
    {
        $valor = $this->validated($campo);

        return is_numeric($valor) ? (int) $valor : null;
    }
}
