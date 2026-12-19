<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Services;

use App\Modules\Auditoria\DTOs\{FiltrosAuditoria, PontoDeAtencao, ResumoDoDia, ResumoDoPeriodo};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Support\DiaLocal;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Consulta;
use Illuminate\Support\{Collection, LazyCollection};
use Illuminate\Support\Facades\DB;

/**
 * Leitura da trilha de auditoria para a tela do dono da rede (um periodo de 1 a 31 dias) e para
 * a exportacao (planilha de um periodo, PDF do dia) — a mesma consulta para os tres.
 *
 * A rede e SEMPRE filtrada explicitamente: o escopo de leitura do model so restringe quando
 * ha usuario logado (no console, na fila e no cron ele nao filtra nada). O dia e o do fuso
 * da auditoria, convertido para um intervalo UTC — nunca `whereDate`, que cortaria o dia as
 * 21h de Brasilia.
 *
 * Uma operacao e um lote (`batch_uuid`, uma requisicao de escrita); linha sem lote (console,
 * download por GET) e uma operacao sozinha.
 */
class AuditoriaService
{
    public const POR_PAGINA = 50;

    /** Itens da lista curta de pontos de atencao. */
    public const LIMITE_PONTOS = 10;

    /**
     * Atividades do periodo (`$ate` inclusive), mais recentes primeiro, paginadas por cursor. Quem fez nao vem
     * carregado: o Narrador usa as colunas da linha (`causer_nome`, `causer_id`).
     *
     * @return CursorPaginator<int, Atividade>
     */
    public function paginaDoPeriodo(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros, ?string $cursor = null): CursorPaginator
    {
        return $this->consultaDoPeriodo($rede, $de, $ate, $filtros)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::POR_PAGINA, ['*'], 'cursor', $cursor);
    }

    /**
     * As `$limite` atividades mais recentes do dia, na ordem da tela, de uma vez (o PDF do
     * dia). Quantas ficaram de fora sai do resumo: `atividades` conta o dia inteiro.
     *
     * @return Collection<int, Atividade>
     */
    public function ultimasDoDia(Rede|int $rede, string $dia, FiltrosAuditoria $filtros, int $limite): Collection
    {
        return $this->consultaDoDia($rede, $dia, $filtros)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limite)
            ->get();
    }

    /**
     * Atividades de um periodo (dias inteiros do fuso da auditoria, `$ate` inclusive), em ordem
     * cronologica, lidas em pedacos de `$pedaco` — memoria constante para a planilha, que pode
     * ter milhares de linhas. Quem percorre decide onde parar.
     *
     * @return LazyCollection<int, Atividade>
     */
    public function doPeriodo(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros, int $pedaco = 500): LazyCollection
    {
        return $this->consultaDoPeriodo($rede, $de, $ate, $filtros)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy($pedaco);
    }

    /**
     * Linhas e operacoes do periodo, com todos os filtros (o cabecalho da linha do tempo).
     *
     * @return array{atividades: int, operacoes: int}
     */
    public function totais(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros): array
    {
        $operacao = $this->operacao();

        $totais = $this->consultaDoPeriodo($rede, $de, $ate, $filtros)->toBase()
            ->selectRaw("count(*) as atividades, count(distinct {$operacao}) as operacoes")
            ->first();

        return [
            'atividades' => (int) ($totais->atividades ?? 0),
            'operacoes' => (int) ($totais->operacoes ?? 0),
        ];
    }

    /**
     * A coluna Resumo: quem fez o que e os pontos de atencao do periodo. Recebe os filtros da
     * tela mas usa so o ESCOPO deles (periodo e unidade) — pessoa, categoria, modulo e ponto nao
     * reduzem a coluna, senao filtrar uma pessoa faria sumir as outras.
     */
    public function resumoDoPeriodo(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros): ResumoDoPeriodo
    {
        $redeId = $this->redeId($rede);
        $base = $this->consultaDoPeriodo($redeId, $de, $ate, $filtros->escopo());
        [$totalPontos, $pontosPorTipo] = $this->contarPontos($base);

        return new ResumoDoPeriodo(
            porPessoa: $this->porPessoa($base, $redeId),
            totalPontos: $totalPontos,
            pontosPorTipo: $pontosPorTipo,
        );
    }

    /** Totais, o que cada pessoa fez e os pontos de atencao do dia (com os mesmos filtros). */
    public function resumoDoDia(Rede|int $rede, string $dia, FiltrosAuditoria $filtros): ResumoDoDia
    {
        $redeId = $this->redeId($rede);
        $base = $this->consultaDoDia($redeId, $dia, $filtros);
        $operacao = $this->operacao();

        $totais = (clone $base)->toBase()
            ->selectRaw("count(*) as atividades, count(distinct {$operacao}) as operacoes")
            ->first();

        [$totalPontos, $pontosPorTipo] = $this->contarPontos($base);

        return new ResumoDoDia(
            atividades: (int) ($totais->atividades ?? 0),
            operacoes: (int) ($totais->operacoes ?? 0),
            porPessoa: $this->porPessoa($base, $redeId),
            totalPontos: $totalPontos,
            pontosPorTipo: $pontosPorTipo,
            pontos: $totalPontos > 0 ? $this->listarPontos($base, $redeId) : new Collection,
        );
    }

    /**
     * Lotes da pagina que a fronteira do cursor partiu: o mesmo lote tem linhas (no dia e nos
     * filtros) depois da ultima linha da pagina — a operacao continua na proxima — ou antes da
     * primeira — comecou na anterior. A paginacao segue por LINHA de proposito: lotes de
     * requisicoes simultaneas se intercalam no tempo, e esticar a pagina ate o fim de um lote
     * faria o cursor pular as linhas de outra operacao. A tela so avisa.
     *
     * @param  CursorPaginator<int, Atividade>  $pagina  uma pagina de `paginaDoPeriodo` com o mesmo periodo e filtros
     * @return array{proxima: list<string>, anterior: list<string>}
     */
    public function operacoesPartidas(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros, CursorPaginator $pagina): array
    {
        /** @var Collection<int, Atividade> $itens */
        $itens = collect($pagina->items());
        $lotes = $itens->pluck('batch_uuid')->filter()->unique()->values()->all();

        if ($lotes === []) {
            return ['proxima' => [], 'anterior' => []];
        }

        return [
            'proxima' => $pagina->nextCursor() !== null
                ? $this->lotesAlemDe($rede, $de, $ate, $filtros, $lotes, $itens->last(), '<')
                : [],
            'anterior' => $pagina->previousCursor() !== null
                ? $this->lotesAlemDe($rede, $de, $ate, $filtros, $lotes, $itens->first(), '>')
                : [],
        ];
    }

    /**
     * Pessoas e unidades que os filtros da tela oferecem: so da rede, incluindo quem ja saiu
     * da equipe e unidade encerrada (o passado delas continua na trilha). Sem os escopos
     * globais porque o SoftDeletes as esconderia; a rede vai explicita.
     *
     * @return array{pessoas: Collection<int, Usuario>, unidades: Collection<int, Empresa>}
     */
    public function opcoesDosFiltros(Rede|int $rede): array
    {
        $redeId = $this->redeId($rede);

        return [
            'pessoas' => Usuario::withoutGlobalScopes()
                ->where('rede_id', $redeId)
                ->orderBy('nome')
                ->get(['id', 'nome', 'deleted_at']),
            'unidades' => Empresa::withoutGlobalScopes()
                ->where('rede_id', $redeId)
                ->orderBy('nome')
                ->get(['id', 'nome', 'deleted_at']),
        ];
    }

    /** @return Builder<Atividade> */
    private function consultaDoDia(Rede|int $rede, string $dia, FiltrosAuditoria $filtros): Builder
    {
        return $this->consultaDoPeriodo($rede, $dia, $dia, $filtros);
    }

    /**
     * A consulta da tela, do PDF e da planilha: da meia-noite de `$de` a meia-noite seguinte a
     * `$ate`, no fuso da auditoria, convertidas para UTC.
     *
     * @return Builder<Atividade>
     */
    private function consultaDoPeriodo(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros): Builder
    {
        $fuso = (string) config('auditoria.fuso');
        [$inicio] = DiaLocal::intervaloUtc($de, $fuso);
        [, $fim] = DiaLocal::intervaloUtc($ate, $fuso);

        return Atividade::query()
            ->where('rede_id', $this->redeId($rede))
            ->where('created_at', '>=', $inicio)
            ->where('created_at', '<', $fim)
            ->when($filtros->pessoa, fn (Builder $q, int $pessoa) => $this->daPessoa($q, $pessoa))
            ->when($filtros->unidade, fn (Builder $q, int $unidade) => $q->where('empresa_id', $unidade))
            ->when($filtros->categoria, fn (Builder $q, CategoriaAuditoria $categoria) => $q->where('log_name', $categoria->value))
            ->when($filtros->modulo, fn (Builder $q, ModuloAuditoria $modulo) => $q->whereIn('subject_type', $modulo->tiposDeRegistro()))
            ->when($filtros->ponto, fn (Builder $q, TipoPontoDeAtencao $ponto) => $q->where(fn (Builder $ou) => $ponto->restringir($ou)))
            ->when($filtros->soAtencao, fn (Builder $q) => $this->algumPonto($q));
    }

    /**
     * Restringe a consulta as linhas com ALGUM ponto de atencao (OU de todos os tipos).
     *
     * @param  Builder<Atividade>  $consulta
     * @return Builder<Atividade>
     */
    private function algumPonto(Builder $consulta): Builder
    {
        return $consulta->where(function (Builder $algum): void {
            foreach (TipoPontoDeAtencao::cases() as $tipo) {
                $algum->orWhere(fn (Builder $q) => $tipo->restringir($q));
            }
        });
    }

    /**
     * O que a pessoa fez e os acessos sem login contra a conta dela (tentativas de entrada,
     * 2FA redefinido pelo suporte): o dono que filtra "Maria" quer ver quem tentou entrar
     * como Maria. Alteracao sem login no cadastro dela nao entra — nao foi ela nem um acesso.
     *
     * @param  Builder<Atividade>  $consulta
     * @return Builder<Atividade>
     */
    private function daPessoa(Builder $consulta, int $pessoa): Builder
    {
        $usuario = (new Usuario)->getMorphClass();

        return $consulta->where(fn (Builder $ou) => $ou
            ->where(fn (Builder $fez) => $fez->where('causer_type', $usuario)->where('causer_id', $pessoa))
            ->orWhere(fn (Builder $naConta) => $naConta
                ->where('log_name', CategoriaAuditoria::Acessos->value)
                ->whereNull('causer_id')
                ->where('subject_type', $usuario)
                ->where('subject_id', $pessoa)));
    }

    /**
     * @param  Builder<Atividade>  $base
     * @return Collection<int, array{id: int, nome: string, atividades: int, operacoes: int, atencao: int}>
     */
    private function porPessoa(Builder $base, int $redeId): Collection
    {
        $operacao = $this->operacao();

        $linhas = (clone $base)
            ->where('causer_type', (new Usuario)->getMorphClass())
            ->whereNotNull('causer_id')
            ->toBase()
            ->select('causer_id')
            ->selectRaw("max(causer_nome) as causer_nome, count(*) as atividades, count(distinct {$operacao}) as operacoes")
            ->groupBy('causer_id')
            ->get();

        // Operacoes de cada pessoa com algum ponto de atencao (uma consulta agrupada a mais).
        $atencao = $this->algumPonto(clone $base)
            ->where('causer_type', (new Usuario)->getMorphClass())
            ->whereNotNull('causer_id')
            ->toBase()
            ->select('causer_id')
            ->selectRaw("count(distinct {$operacao}) as operacoes")
            ->groupBy('causer_id')
            ->pluck('operacoes', 'causer_id');

        // Nome atual (a pessoa pode ter sido renomeada). Sem os escopos globais porque o
        // SoftDeletes esconderia quem ja saiu da equipe e, sem login, o escopo de rede nao
        // filtra — a rede vai explicita.
        $nomes = Usuario::withoutGlobalScopes()
            ->where('rede_id', $redeId)
            ->whereIn('id', $linhas->pluck('causer_id'))
            ->pluck('nome', 'id');

        return $linhas
            ->map(fn (object $linha): array => [
                'id' => (int) $linha->causer_id,
                'nome' => (string) ($nomes[$linha->causer_id] ?? $linha->causer_nome ?? "Usuário #{$linha->causer_id}"),
                'atividades' => (int) $linha->atividades,
                'operacoes' => (int) $linha->operacoes,
                'atencao' => (int) ($atencao[$linha->causer_id] ?? 0),
            ])
            ->sortBy([['operacoes', 'desc'], ['nome', 'asc']])
            ->values();
    }

    /**
     * Operacoes por tipo de ponto de atencao e o total de operacoes com algum ponto (uma
     * operacao com dois tipos conta uma vez no total), numa consulta so.
     *
     * @param  Builder<Atividade>  $base
     * @return array{0: int, 1: array<string, int>}
     */
    private function contarPontos(Builder $base): array
    {
        $operacao = $this->operacao();

        $partes = array_map(
            fn (TipoPontoDeAtencao $tipo): Consulta => $this->doTipo($base, $tipo)->toBase()
                ->selectRaw("? as tipo, count(distinct {$operacao}) as total", [$tipo->value]),
            TipoPontoDeAtencao::cases(),
        );

        $partes[] = $this->algumPonto(clone $base)
            ->toBase()
            ->selectRaw("? as tipo, count(distinct {$operacao}) as total", ['*']);

        $totais = $this->unirTodas($partes)->pluck('total', 'tipo')->map(fn (mixed $n): int => (int) $n);

        $porTipo = [];
        foreach (TipoPontoDeAtencao::cases() as $tipo) {
            $porTipo[$tipo->value] = $totais[$tipo->value] ?? 0;
        }

        return [$totais['*'] ?? 0, $porTipo];
    }

    /**
     * As LIMITE_PONTOS operacoes mais recentes com ponto de atencao. Cada parte da consulta
     * devolve uma linha por (tipo, operacao); juntar os tipos de uma mesma operacao e feito
     * aqui. O teto cobre o pior caso (uma operacao em todos os tipos).
     *
     * @param  Builder<Atividade>  $base
     * @return Collection<int, PontoDeAtencao>
     */
    private function listarPontos(Builder $base, int $redeId): Collection
    {
        $tabela = (new Atividade)->getTable();
        $operacao = $this->operacao();
        $tipos = TipoPontoDeAtencao::cases();

        $partes = array_map(
            fn (TipoPontoDeAtencao $tipo): Consulta => $this->doTipo($base, $tipo)->toBase()
                ->selectRaw(
                    "max({$tabela}.id) as atividade_id, max({$tabela}.created_at) as momento, ? as tipo, {$operacao} as operacao",
                    [$tipo->value],
                )
                ->groupByRaw($operacao),
            $tipos,
        );

        $linhas = $this->unirTodas($partes)
            ->orderByDesc('momento')
            ->orderByDesc('atividade_id')
            ->limit(self::LIMITE_PONTOS * count($tipos))
            ->get();

        /** @var array<string, array{id: int, tipos: array<string, true>}> $operacoes */
        $operacoes = [];
        foreach ($linhas as $linha) {
            $chave = (string) $linha->operacao;
            $operacoes[$chave]['id'] = max($operacoes[$chave]['id'] ?? 0, (int) $linha->atividade_id);
            $operacoes[$chave]['tipos'][(string) $linha->tipo] = true;
        }
        $operacoes = array_slice($operacoes, 0, self::LIMITE_PONTOS);

        $atividades = Atividade::query()
            ->where('rede_id', $redeId)
            ->whereIn('id', array_column($operacoes, 'id'))
            ->get()
            ->keyBy('id');

        return collect($operacoes)
            ->filter(fn (array $op): bool => $atividades->has($op['id']))
            ->map(fn (array $op): PontoDeAtencao => new PontoDeAtencao(
                $atividades[$op['id']],
                array_values(array_filter($tipos, fn (TipoPontoDeAtencao $t): bool => isset($op['tipos'][$t->value]))),
            ))
            ->values();
    }

    /**
     * Lotes (dentre `$lotes`) com linha alem de `$limite` na ordem da tela (mais recentes
     * primeiro): `<` = depois dela (paginas seguintes), `>` = antes dela (anteriores).
     *
     * @param  list<string>  $lotes
     * @return list<string>
     */
    private function lotesAlemDe(Rede|int $rede, string $de, string $ate, FiltrosAuditoria $filtros, array $lotes, Atividade $limite, string $sentido): array
    {
        return $this->consultaDoPeriodo($rede, $de, $ate, $filtros)
            ->whereIn('batch_uuid', $lotes)
            ->where(fn (Builder $alem) => $alem
                ->where('created_at', $sentido, $limite->created_at)
                ->orWhere(fn (Builder $mesmoSegundo) => $mesmoSegundo
                    ->where('created_at', $limite->created_at)
                    ->where('id', $sentido, $limite->id)))
            ->distinct()
            ->pluck('batch_uuid')
            ->map(fn (mixed $lote): string => (string) $lote)
            ->values()
            ->all();
    }

    /**
     * @param  Builder<Atividade>  $base
     * @return Builder<Atividade>
     */
    private function doTipo(Builder $base, TipoPontoDeAtencao $tipo): Builder
    {
        return (clone $base)->where(fn (Builder $q) => $tipo->restringir($q));
    }

    /** @param non-empty-list<Consulta> $partes */
    private function unirTodas(array $partes): Consulta
    {
        $primeira = array_shift($partes);

        foreach ($partes as $parte) {
            $primeira->unionAll($parte);
        }

        return $primeira;
    }

    /**
     * Chave da operacao em SQL: o lote, ou a propria linha quando nao ha lote. O tipo do texto
     * muda por driver: no Postgres `batch_uuid` e `uuid` e o `coalesce` exige o mesmo tipo dos
     * dois lados, entao os dois viram `text`; `char` e o texto do MySQL e `text` o do SQLite.
     */
    private function operacao(): string
    {
        $tabela = (new Atividade)->getTable();

        return match (DB::connection()->getDriverName()) {
            'pgsql' => "coalesce(cast({$tabela}.batch_uuid as text), cast({$tabela}.id as text))",
            'mysql', 'mariadb' => "coalesce({$tabela}.batch_uuid, cast({$tabela}.id as char))",
            default => "coalesce({$tabela}.batch_uuid, cast({$tabela}.id as text))",
        };
    }

    private function redeId(Rede|int $rede): int
    {
        return $rede instanceof Rede ? (int) $rede->getKey() : $rede;
    }
}
