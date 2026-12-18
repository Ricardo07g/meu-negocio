<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Requests;

use App\Modules\Auditoria\DTOs\FiltrosAuditoria;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria};
use App\Modules\Auditoria\Models\Atividade;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Filtros do relatorio da auditoria (GET). Pessoa e unidade so valem se forem da rede de
 * quem consulta; o dia e o de Sao Paulo e nao pode ser futuro.
 *
 * Autoriza antes de validar: quem nao e Admin recebe 403 sem descobrir se um id existe.
 */
class FiltrarAuditoriaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Atividade::class) ?? false;
    }

    public function rules(): array
    {
        $redeId = $this->user()?->rede_id;

        return [
            'dia' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoje()],
            'pessoa' => ['nullable', 'integer', $this->daRede('usuarios', $redeId)],
            'unidade' => ['nullable', 'integer', $this->daRede('empresas', $redeId)],
            'categoria' => ['nullable', Rule::enum(CategoriaAuditoria::class)],
            'modulo' => ['nullable', Rule::enum(ModuloAuditoria::class)],
            'cursor' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'dia.date_format' => 'Informe o dia no formato AAAA-MM-DD.',
            'dia.before_or_equal' => 'Não há auditoria de um dia que ainda não chegou.',
            'pessoa.exists' => 'Pessoa inválida ou fora da sua rede.',
            'unidade.exists' => 'Unidade inválida ou fora da sua rede.',
            'categoria.enum' => 'Categoria inválida.',
            'modulo.enum' => 'Módulo inválido.',
        ];
    }

    /** Dia consultado (`Y-m-d`, no fuso da auditoria): o informado ou hoje. */
    public function dia(): string
    {
        $dia = $this->validated('dia');

        return is_string($dia) && $dia !== '' ? $dia : $this->hoje();
    }

    public function filtros(): FiltrosAuditoria
    {
        return new FiltrosAuditoria(
            pessoa: $this->inteiro('pessoa'),
            unidade: $this->inteiro('unidade'),
            categoria: CategoriaAuditoria::tryFrom((string) $this->validated('categoria')),
            modulo: ModuloAuditoria::tryFrom((string) $this->validated('modulo')),
        );
    }

    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /** "Hoje" e o de Sao Paulo: as 22h locais o UTC ja virou o dia, e amanha segue futuro. */
    public function hoje(): string
    {
        return CarbonImmutable::now((string) config('auditoria.fuso'))->toDateString();
    }

    /**
     * Filtro invalido numa visita a tela (GET HTML; JSON responde 422): volta para a tela da
     * auditoria que estava aberta — com os filtros validos dela — e o erro na sessao. Vindo de
     * outro lugar (link salvo, endereco digitado, outra tela), cai no dia de hoje sem filtros:
     * o erro e da auditoria e deve aparecer nela. Nunca volta para o proprio endereco invalido.
     */
    protected function getRedirectUrl(): string
    {
        $tela = route('auditoria.index');
        $anterior = $this->redirector->getUrlGenerator()->previous($tela);

        if ($anterior !== $tela && ! str_starts_with($anterior, $tela.'?')) {
            return $tela;
        }

        parse_str((string) parse_url($anterior, PHP_URL_QUERY), $consulta);

        return $consulta == $this->query() ? $tela : $anterior;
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
