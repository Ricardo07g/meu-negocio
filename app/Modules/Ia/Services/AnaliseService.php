<?php

declare(strict_types=1);

namespace App\Modules\Ia\Services;

use App\Exceptions\PlanoLimiteException;
use App\Modules\Ia\Contracts\Ia;
use App\Modules\Ia\DTOs\{PedidoIa, RespostaIa};
use App\Modules\Ia\Enums\{StatusAnalise, TipoAnalise};
use App\Modules\Ia\Exceptions\IaIndisponivelException;
use App\Modules\Ia\Models\AnaliseIa;
use App\Modules\Tenant\Models\Empresa;
use App\Support\PlanoVigente;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Orquestra uma analise por IA. E o unico lugar que conhece a sequencia:
 *
 *     cache -> cota -> provedor -> registro
 *
 * As Actions de cada modulo so entregam o payload mastigado e o schema; nao sabem se
 * houve cache hit, quanto custou nem qual provedor respondeu.
 */
class AnaliseService
{
    public function __construct(private readonly Ia $ia) {}

    /**
     * @throws PlanoLimiteException cota diaria da empresa esgotada
     * @throws IaIndisponivelException provedor desligado, fora do ar ou fora do schema
     */
    public function analisar(Model $analisavel, TipoAnalise $tipo, PedidoIa $pedido, ?int $empresaId = null): AnaliseIa
    {
        $hash = $this->hash($pedido);
        $empresaId ??= $this->empresaDaAnalise($analisavel);

        if ($cacheada = $this->buscarNoCache($analisavel, $tipo, $hash, $empresaId)) {
            return $this->reaproveitar($cacheada);
        }

        if (! $this->ia->estaAtivo()) {
            throw new IaIndisponivelException('provedor nao configurado');
        }

        if ($this->restanteDoDia($empresaId) <= 0) {
            // A recusa vira linha de proposito: sem isso, "quantas vezes batemos no teto"
            // seria invisivel — e e justamente o numero que diz se a franquia esta bem
            // calibrada. Ela nao consome franquia (so `ok` conta), so registra a batida.
            $this->registrar($analisavel, $tipo, $hash, $pedido, StatusAnalise::RecusadoCota, empresaId: $empresaId);

            throw new PlanoLimiteException('analises por IA no dia');
        }

        try {
            $resposta = $this->ia->analisar($pedido);
        } catch (IaIndisponivelException $e) {
            $this->registrar(
                $analisavel, $tipo, $hash, $pedido, StatusAnalise::Erro,
                empresaId: $empresaId, erro: $e->getMessage(),
            );

            throw $e;
        }

        return $this->registrar(
            $analisavel, $tipo, $hash, $pedido, StatusAnalise::Ok,
            empresaId: $empresaId, resposta: $resposta,
        );
    }

    // ██████╗ ██████╗ ████████╗ █████╗
    // ██╔════╝██╔═══██╗╚══██╔══╝██╔══██╗
    // ██║     ██║   ██║   ██║   ███████║
    // ██║     ██║   ██║   ██║   ██╔══██║
    // ╚██████╗╚██████╔╝   ██║   ██║  ██║
    //  ╚═════╝ ╚═════╝    ╚═╝   ╚═╝  ╚═╝

    /**
     * Analises que a empresa realmente gastou hoje (no dia do lojista).
     *
     * Conta so as que chamaram o provedor com sucesso, e isso e deliberado nas duas pontas:
     *
     *  - **Cache hit nao conta.** Reaproveitar nao cria linha, entao reanalisar uma carteira
     *    que nao mudou sai de graca. E a propriedade que torna o botao seguro de clicar.
     *  - **Erro nao conta.** Cobrar uma analise por uma falha nossa seria injusto; o laco de
     *    retentativa e barrado pelo `throttle` da rota, nao pela franquia.
     */
    public function analisesDoDia(?int $empresaId = null): int
    {
        $empresaId ??= $this->empresaId();

        return AnaliseIa::query()
            ->where('empresa_id', $empresaId)
            ->where('status', StatusAnalise::Ok->value)
            ->doDiaCorrente()
            ->count();
    }

    /**
     * Franquia diaria de analises da licenca da unidade. Zero = plano sem IA.
     *
     * Recebe a empresa em vez de sempre resolver do contexto para nao correr o risco de
     * comparar o consumo de uma unidade com a franquia de outra — a licenca e por empresa
     * (ADR-0013), e duas unidades da mesma rede podem estar em planos diferentes.
     */
    public function limiteDoDia(?int $empresaId = null): int
    {
        $plano = $empresaId === null
            ? PlanoVigente::resolver()
            : Empresa::with('plano')->find($empresaId)?->plano;

        return $plano === null ? 0 : (int) $plano->limite_analises_ia_dia;
    }

    public function restanteDoDia(?int $empresaId = null): int
    {
        return max(0, $this->limiteDoDia($empresaId) - $this->analisesDoDia($empresaId));
    }

    /**
     * Consumo do mes corrente para a tela de assinatura.
     *
     * `taxa_cache` e a metrica que diz se o desenho esta funcionando: quanto maior, mais
     * pedidos foram atendidos sem gastar franquia nem token — e o cache por hash e justamente
     * o que torna a feature barata.
     *
     * Tokens e custo continuam aqui mesmo nao sendo mais a unidade que barra: sao eles que
     * dizem se a franquia de analises esta bem calibrada em relacao ao gasto real.
     *
     * @return array{analises: int, reaproveitamentos: int, taxa_cache: int, tokens: int, custo: float}
     */
    public function estatisticasDoMes(?int $empresaId = null): array
    {
        $empresaId ??= $this->empresaId();

        $linhas = AnaliseIa::query()
            ->where('empresa_id', $empresaId)
            // Mes do fuso da franquia (`ia.fuso`), nao o mes UTC: a virada nao pode cair as 21h.
            ->where('created_at', '>=', CarbonImmutable::now((string) config('ia.fuso'))->startOfMonth()->utc())
            ->get(['tokens_entrada', 'tokens_saida', 'custo_estimado', 'reaproveitacoes']);

        $chamadas = $linhas->count();
        $reaproveitamentos = (int) $linhas->sum('reaproveitacoes');
        $pedidos = $chamadas + $reaproveitamentos;

        return [
            'analises' => $chamadas,
            'reaproveitamentos' => $reaproveitamentos,
            'taxa_cache' => $pedidos > 0 ? (int) round($reaproveitamentos / $pedidos * 100) : 0,
            'tokens' => (int) $linhas->sum(fn (AnaliseIa $a): int => $a->tokensTotais()),
            'custo' => round((float) $linhas->sum('custo_estimado'), 4),
        ];
    }

    /**
     * Hash do pedido, para a tela saber se a analise guardada ainda corresponde a carteira
     * de hoje. Sem isso o usuario ve um texto antigo sem nenhuma pista de que ele envelheceu.
     */
    public function hashDoPedido(PedidoIa $pedido): string
    {
        return $this->hash($pedido);
    }

    /** A feature aparece na tela? Precisa de licenca com cota E de provedor configurado. */
    public function disponivel(?int $empresaId = null): bool
    {
        return $this->limiteDoDia($empresaId) > 0 && $this->ia->estaAtivo();
    }

    // ██████╗ █████╗  ██████╗██╗  ██╗███████╗
    // ██╔════╝██╔══██╗██╔════╝██║  ██║██╔════╝
    // ██║     ███████║██║     ███████║█████╗
    // ██║     ██╔══██║██║     ██╔══██║██╔══╝
    // ╚██████╗██║  ██║╚██████╗██║  ██║███████╗
    //  ╚═════╝╚═╝  ╚═╝ ╚═════╝╚═╝  ╚═╝╚══════╝

    /**
     * A chave do cache.
     *
     * Entra tudo que muda a resposta esperada: os dados, o **texto das instrucoes**, o schema,
     * o modelo e a versao do prompt.
     *
     * As instrucoes entram por licao aprendida: com o hash so sobre dados+versao+modelo, editar
     * o prompt sem lembrar de bumpar `versaoPrompt` a mao servia resultado velho em silencio —
     * o mesmo "alguem vai esquecer" que motivou nao invalidar cache por evento de venda.
     * `versaoPrompt` continua existindo, mas como rotulo legivel no historico; a correcao nao
     * depende mais de ninguem lembrar dele.
     *
     * O que NAO entra e data crua: o payload chega ja classificado justamente para o hash so
     * mudar quando o negocio mudou, e nao a cada virada de dia.
     */
    private function hash(PedidoIa $pedido): string
    {
        return hash('sha256', json_encode([
            'dados' => $pedido->dados,
            'instrucoes' => $pedido->instrucoes,
            'schema' => $pedido->schema,
            'versao' => $pedido->versaoPrompt,
            'modelo' => $this->ia->modelo(),
        ], JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * O `empresa_id` explicito e redundante com o global scope enquanto ha usuario logado — e
     * e essa a condicao que nao da para assumir. Os scopes ficam inertes sem autenticacao
     * (job de fila, comando agendado), e ai esta consulta ficaria sem barreira nenhuma.
     * As consultas vizinhas (`analisesDoDia`, `estatisticasDoMes`) ja filtram assim.
     */
    private function buscarNoCache(Model $analisavel, TipoAnalise $tipo, string $hash, ?int $empresaId): ?AnaliseIa
    {
        $analise = AnaliseIa::query()
            ->when($empresaId !== null, fn ($query) => $query->where('empresa_id', $empresaId))
            ->where('analisavel_type', $analisavel->getMorphClass())
            ->where('analisavel_id', $analisavel->getKey())
            ->where('tipo', $tipo->value)
            ->where('hash_entrada', $hash)
            ->where('status', StatusAnalise::Ok->value)
            ->latest('created_at')
            ->first();

        return $analise?->dentroDaValidade() ? $analise : null;
    }

    private function reaproveitar(AnaliseIa $analise): AnaliseIa
    {
        $analise->increment('reaproveitacoes');
        $analise->forceFill(['ultima_reaproveitacao_em' => now()])->save();

        return $analise;
    }

    private function registrar(
        Model $analisavel,
        TipoAnalise $tipo,
        string $hash,
        PedidoIa $pedido,
        StatusAnalise $status,
        ?int $empresaId = null,
        ?RespostaIa $resposta = null,
        ?string $erro = null,
    ): AnaliseIa {
        $precos = (array) config("ia.drivers.{$this->driverAtivo()}.precos", ['entrada' => 0, 'saida' => 0]);

        $custo = $resposta === null ? 0.0 : $resposta->custoEstimado(
            (float) ($precos['entrada'] ?? 0),
            (float) ($precos['saida'] ?? 0),
        );

        return AnaliseIa::create([
            'empresa_id' => $empresaId,
            'usuario_id' => auth()->id(),
            'analisavel_type' => $analisavel->getMorphClass(),
            'analisavel_id' => $analisavel->getKey(),
            'tipo' => $tipo->value,
            'status' => $status->value,
            'hash_entrada' => $hash,
            'versao_prompt' => $pedido->versaoPrompt,
            'modelo' => $this->ia->modelo(),
            'resultado' => $resposta?->dados,
            'erro' => $erro,
            'tokens_entrada' => $resposta === null ? 0 : $resposta->tokensEntrada,
            'tokens_saida' => $resposta === null ? 0 : $resposta->tokensSaida,
            'custo_estimado' => $custo,
            'duracao_ms' => $resposta === null ? 0 : $resposta->duracaoMs,
        ]);
    }

    private function driverAtivo(): string
    {
        return (string) config('ia.driver');
    }

    private function empresaId(): ?int
    {
        return PlanoVigente::empresaId();
    }

    /**
     * A unidade dona da cota e do carimbo sai do PROPRIO analisavel sempre que ele souber
     * dizer qual e.
     *
     * Antes vinha de `PlanoVigente::empresaId()`, que tem fallback para a empresa default do
     * usuario — e foi exatamente esse fallback que produziu o bug da carteira: analisar a
     * unidade X e carimbar/debitar a Y. Derivando do analisavel, a divergencia deixa de ser
     * evitada por disciplina do chamador e passa a ser irrepresentavel.
     *
     * O contexto so entra quando o analisavel e rede-level (um `Cliente`, por exemplo) e
     * portanto nao tem unidade para oferecer; nesse caso o chamador pode passar `$empresaId`
     * explicitamente em `analisar()`.
     */
    private function empresaDaAnalise(Model $analisavel): ?int
    {
        if ($analisavel instanceof Empresa) {
            return (int) $analisavel->getKey();
        }

        $doModelo = $analisavel->getAttribute('empresa_id');

        return $doModelo !== null ? (int) $doModelo : $this->empresaId();
    }
}
