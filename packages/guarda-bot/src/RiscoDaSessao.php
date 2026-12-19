<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Contracts\Cache\{Factory, Repository};
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Ricardo07g\GuardaBot\Eventos\AutomacaoSuspeita;
use Throwable;

/**
 * Memoria curta de risco por sessao: guarda os motivos da janela e resume em
 * baixo / medio / alto. Falha de cache nunca derruba a requisicao.
 */
final class RiscoDaSessao
{
    public function __construct(
        private readonly Factory $cache,
        private readonly Dispatcher $eventos,
    ) {}

    /**
     * Soma os motivos ao risco da sessao e devolve o nivel.
     *
     * Com `$persistir` falso o cache nao e lido nem gravado: o nivel sai so dos
     * motivos desta chamada (o anterior conta como baixo). E o caminho do POST
     * publico, cuja sessao o `regenerate()` do login torna orfa (e robo sem
     * cookie ganha uma sessao nova a cada POST): gravar so encheria o cache.
     *
     * @param  array<string, int>  $motivos  motivo => peso
     */
    public function registrar(Request $request, array $motivos, bool $observacao, bool $persistir = true): NivelDeRisco
    {
        $contexto = Contexto::de($request);
        $agora = now()->getTimestamp();

        // So motivo com peso entra na janela: peso 0 nao grava nem renova tempo.
        $novos = [];
        foreach ($motivos as $motivo => $peso) {
            if ((int) $peso > 0) {
                $novos[(string) $motivo] = ['peso' => (int) $peso, 'em' => $agora];
            }
        }

        $guardada = $persistir ? $this->ler($contexto) : null;
        $anterior = $this->calcular($this->pesos($guardada));

        // Nada com peso: devolve o nivel real da sessao (baixo, sem persistir), sem
        // gravar nem emitir.
        if ($novos === []) {
            return $anterior;
        }

        $janela = $this->mesclar($guardada ?? [], $novos);

        // `$guardada` nulo = sem persistir, sem sessao ou leitura falhou: nao grava,
        // para nao sobrescrever uma janela que nao conseguimos ler.
        if ($guardada !== null && $this->precisaGravar($guardada, $novos)) {
            $this->gravar($contexto, $janela);
        }

        $pesos = $this->pesos($janela);
        $nivel = $this->calcular($pesos);

        if ($nivel->acimaDe($anterior)) {
            $this->eventos->dispatch(new AutomacaoSuspeita($nivel, $pesos, $contexto, $observacao));
        }

        return $nivel;
    }

    public function nivel(Request $request): NivelDeRisco
    {
        return $this->calcular($this->pesos($this->ler(Contexto::de($request))));
    }

    /**
     * @param  array<string, array{peso: int, em: int}>|null  $janela
     * @return array<string, int>
     */
    private function pesos(?array $janela): array
    {
        $pesos = [];

        foreach ($janela ?? [] as $motivo => $registro) {
            if ($registro['peso'] > 0) {
                $pesos[$motivo] = $registro['peso'];
            }
        }

        return $pesos;
    }

    /**
     * @param  array<string, int>  $pesos
     */
    private function calcular(array $pesos): NivelDeRisco
    {
        $motivos = array_keys($pesos);
        $volumeSuave = isset($pesos['volume_suave']);

        if (array_intersect($motivos, (array) config('guarda-bot.risco.motivos_fortes', [])) !== []) {
            return NivelDeRisco::Alto;
        }

        if ($volumeSuave && array_intersect($motivos, (array) config('guarda-bot.risco.motivos_de_ambiente', [])) !== []) {
            return NivelDeRisco::Alto;
        }

        if ($volumeSuave || array_sum($pesos) >= (int) config('guarda-bot.risco.limiar_atencao', 40)) {
            return NivelDeRisco::Medio;
        }

        return NivelDeRisco::Baixo;
    }

    /**
     * Grava so quando a janela muda de verdade: motivo novo, motivo que volta com
     * peso maior ou horario guardado com mais de 1/4 da janela. Motivo persistente
     * (o mesmo sinal em toda tela) nao regrava o cache a cada requisicao; o custo e
     * o motivo vencer ate 1/4 da janela antes.
     *
     * @param  array<string, array{peso: int, em: int}>  $guardada
     * @param  array<string, array{peso: int, em: int}>  $novos
     */
    private function precisaGravar(array $guardada, array $novos): bool
    {
        $renovarApos = intdiv($this->janelaEmSegundos(), 4);

        foreach ($novos as $motivo => $registro) {
            $atual = $guardada[$motivo] ?? null;

            if ($atual === null
                || $registro['peso'] > $atual['peso']
                || $renovarApos < $registro['em'] - $atual['em']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Motivo repetido fica com o maior peso e o carimbo de tempo renovado.
     *
     * @param  array<string, array{peso: int, em: int}>  $janela
     * @param  array<string, array{peso: int, em: int}>  $novos
     * @return array<string, array{peso: int, em: int}>
     */
    private function mesclar(array $janela, array $novos): array
    {
        foreach ($novos as $motivo => $registro) {
            $registro['peso'] = max($registro['peso'], $janela[$motivo]['peso'] ?? 0);
            $janela[$motivo] = $registro;
        }

        return $janela;
    }

    /**
     * Janela guardada, sem os motivos vencidos. Null sem sessao ou com cache fora.
     *
     * @return array<string, array{peso: int, em: int}>|null
     */
    private function ler(Contexto $contexto): ?array
    {
        if ($contexto->sessao === null) {
            return null;
        }

        try {
            $guardada = $this->loja()->get($this->chave($contexto));
        } catch (Throwable $e) {
            $this->avisarFalha($e);

            return null;
        }

        if (! is_array($guardada)) {
            return [];
        }

        $limite = now()->getTimestamp() - $this->janelaEmSegundos();

        return array_filter(
            $guardada,
            static fn ($registro): bool => is_array($registro)
                && isset($registro['peso'], $registro['em'])
                && $registro['em'] > $limite,
        );
    }

    /**
     * @param  array<string, array{peso: int, em: int}>  $janela
     */
    private function gravar(Contexto $contexto, array $janela): void
    {
        if ($contexto->sessao === null) {
            return;
        }

        try {
            $this->loja()->put($this->chave($contexto), $janela, $this->janelaEmSegundos());
        } catch (Throwable $e) {
            $this->avisarFalha($e);
        }
    }

    private function loja(): Repository
    {
        $nome = config('guarda-bot.cache_store');

        return $this->cache->store(is_string($nome) && $nome !== '' ? $nome : null);
    }

    private function chave(Contexto $contexto): string
    {
        return 'guarda-bot:risco:'.$contexto->sessao;
    }

    private function janelaEmSegundos(): int
    {
        return max(1, (int) config('guarda-bot.risco.janela_minutos', 30)) * 60;
    }

    private function avisarFalha(Throwable $e): void
    {
        Log::warning('GuardaBot: cache indisponivel, risco da sessao calculado so com a requisicao atual.', [
            'excecao' => $e::class,
        ]);
    }
}
