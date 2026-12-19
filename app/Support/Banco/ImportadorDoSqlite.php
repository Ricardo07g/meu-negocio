<?php

declare(strict_types=1);

namespace App\Support\Banco;

use Illuminate\Database\Connection;
use PDOException;
use Throwable;
use UnexpectedValueException;

/**
 * Copia os dados do SQLite de producao para um Postgres que ja rodou as mesmas
 * migrations (ADR-0027, Etapa 1). Ferramenta de operacao, rodada pelo entrypoint no
 * deploy da troca: le e grava o banco inteiro, de todas as redes, por isso consulta
 * as tabelas direto, sem os models e seus escopos de rede/empresa. Adaptado do importador do build-os, com o mesmo
 * algoritmo; o que muda aqui esta marcado como "Meu Negocio".
 *
 * O schema vem das migrations, e nao do SQLite: o Postgres fica identico ao que o CI
 * testa. Daqui so vem as linhas.
 *
 * - Tudo numa transacao: ou copia tudo, ou nada — inclusive o esvaziamento do destino.
 * - Respeita as chaves estrangeiras sem desliga-las (o que exigiria superusuario):
 *   copia na ordem das dependencias, e num ciclo ou numa autorreferencia grava a
 *   coluna vazia e a preenche no fim.
 * - Acerta as sequencias de id e confere a contagem de cada tabela.
 * - Meu Negocio: "destino novo" = `redes` e `usuarios` vazias. Uma migration grava os
 *   planos e o seed de cada deploy grava permissoes, entao o Postgres da troca nunca
 *   esta vazio; as tabelas copiadas sao esvaziadas (TRUNCATE ... RESTART IDENTITY
 *   CASCADE) dentro da mesma transacao da copia. Com rede ou usuario no destino, nao
 *   faz nada — nem confere as migrations —: rodar de novo nunca duplica nem apaga.
 * - Meu Negocio: cada valor e conferido contra o tipo da coluna no Postgres antes de
 *   gravar (booleano 0/1, JSON valido, UTF-8 valido, sem byte nulo, data no formato do
 *   Laravel...). Tipo de coluna que o importador nao conhece: recusa antes de comecar.
 *   Linha que o Postgres recusaria aborta tudo, e a mensagem diz tabela, id e coluna —
 *   nunca o conteudo da linha, que pode ser dado pessoal.
 */
final class ImportadorDoSqlite
{
    /** Ficam de fora: sao do servidor antigo (sessoes, cache, fila), e nao dados. */
    public const PULAR_POR_PADRAO = ['cache', 'cache_locks', 'sessions', 'jobs', 'failed_jobs', 'job_batches'];

    /** Com uma linha em qualquer uma delas, o destino ja esta em uso. */
    private const TABELAS_EM_USO = ['redes', 'usuarios'];

    private const LOTE = 500;

    /** Limite de parametros por comando do protocolo do Postgres. */
    private const PARAMETROS_POR_COMANDO = 65535;

    private const ERROS_LISTADOS = 20;

    /**
     * Os tipos de coluna do Postgres que o importador sabe conferir. Outro tipo numa
     * tabela copiada (uma migration nova com bytea, jsonb, timestamptz...) recusa a
     * importacao antes de comecar: melhor ajustar aqui do que adivinhar a conversao.
     */
    private const TIPOS = [
        'smallint' => 'inteiro',
        'integer' => 'inteiro',
        'bigint' => 'inteiro',
        'numeric' => 'decimal',
        'boolean' => 'booleano',
        'character varying' => 'texto',
        'text' => 'texto',
        'date' => 'data',
        'timestamp without time zone' => 'data_hora',
        'time without time zone' => 'hora',
        'json' => 'json',
        'uuid' => 'uuid',
    ];

    /** O que o Laravel grava no SQLite; o Postgres le outros formatos de outro jeito (DateStyle). */
    private const FORMATO_DATA = '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2}(\.\d{1,6})?)?$/';

    private const FORMATO_HORA = '/^\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?$/';

    private const FORMATO_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** SQLSTATE do Postgres => explicacao. O texto do erro do banco nao sai: ele traz os valores. */
    private const MOTIVOS_DO_POSTGRES = [
        '23502' => 'campo obrigatório vazio',
        '23503' => 'aponta para uma linha que não existe (chave estrangeira)',
        '23505' => 'repete um valor que precisa ser único',
        '23514' => 'valor fora do permitido pela coluna',
        '22001' => 'texto maior do que a coluna aceita',
        '22003' => 'número fora do limite da coluna',
        '22007' => 'data ou hora inválida',
        '22008' => 'data ou hora que não existe',
        '22021' => 'byte inválido para UTF-8',
        '22P02' => 'valor inválido para o tipo da coluna',
    ];

    /**
     * @var array<string, array<string, array{tipo: string, nulavel: bool, sequencia: bool, sempre_gerada: bool, tamanho: int|null}>>
     */
    private array $colunasDestino = [];

    public function __construct(private Connection $origem, private Connection $destino) {}

    /**
     * @param  list<string>  $pular  tabelas a deixar de fora, alem de `migrations`
     * @return array<string, int>|null linhas copiadas por tabela; `null` se o destino
     *                                 ja tinha redes ou usuarios e nada foi feito
     */
    public function importar(array $pular = self::PULAR_POR_PADRAO): ?array
    {
        if ($this->destino->getDriverName() !== 'pgsql') {
            throw new ImportacaoRecusada('O banco de destino precisa ser Postgres.');
        }

        if ($this->origem->getDriverName() !== 'sqlite') {
            throw new ImportacaoRecusada('O banco de origem precisa ser SQLite.');
        }

        $this->carregarColunasDoDestino();
        $pular = array_values(array_unique([...$pular, self::tabelaDeMigrations()]));
        $this->exigirTabelasEmUso($pular);

        // A troca ja foi feita: nada mais a conferir. Um deploy com migration nova roda
        // o migrate so no Postgres, e acusar "migrations diferentes" aqui derrubaria o
        // container enquanto a variavel de importacao existir.
        if (self::destinoEmUso($this->destino)) {
            return null;
        }

        $this->exigirMesmasMigrations();
        $tabelas = $this->tabelasACopiar($pular);
        $this->exigirRedesNaOrigem();
        $leitura = $this->conferirColunas($tabelas);

        [$ordem, $adiadas] = $this->ordemDeInsercao($tabelas, $this->chavesEstrangeiras($tabelas, $pular));

        return $this->destino->transaction(function () use ($tabelas, $ordem, $adiadas, $leitura): array {
            $this->travarDestinoNovo();
            $this->esvaziar($tabelas);

            $pendentes = [];

            foreach ($ordem as $tabela) {
                try {
                    $pendentes[$tabela] = $this->copiarTabela($tabela, $leitura[$tabela], $adiadas[$tabela] ?? []);
                } catch (ImportacaoRecusada $e) {
                    throw $e;
                } catch (Throwable $e) {
                    // A mensagem original pode trazer SQL com valores: so classe e tabela.
                    throw new ImportacaoRecusada('Erro inesperado ('.class_basename($e).") ao copiar {$tabela}.");
                }
            }

            $this->preencherColunasAdiadas($pendentes);
            $this->acertarSequencias($ordem);

            return $this->conferirContagens($ordem);
        });
    }

    // =========================================================================
    // Conferencias antes de gravar
    // =========================================================================

    private function carregarColunasDoDestino(): void
    {
        $linhas = $this->destino->select(
            "select table_name, column_name, data_type, is_nullable, character_maximum_length,
                    (column_default like 'nextval(%' or is_identity = 'YES') as sequencia,
                    coalesce(identity_generation, '') = 'ALWAYS' as sempre_gerada
               from information_schema.columns
              where table_schema = current_schema()
                and table_name in (select table_name from information_schema.tables
                                    where table_schema = current_schema() and table_type = 'BASE TABLE')"
        );

        foreach ($linhas as $linha) {
            $this->colunasDestino[$linha->table_name][$linha->column_name] = [
                'tipo' => (string) $linha->data_type,
                'nulavel' => $linha->is_nullable === 'YES',
                'sequencia' => (bool) $linha->sequencia,
                'sempre_gerada' => (bool) $linha->sempre_gerada,
                'tamanho' => $linha->character_maximum_length === null ? null : (int) $linha->character_maximum_length,
            ];
        }
    }

    /**
     * Meu Negocio: `redes` e `usuarios` dizem se o destino ja recebeu os dados. Sem
     * elas, ou com uma delas pulada, a importacao rodaria de novo a cada deploy.
     *
     * @param  list<string>  $pular
     */
    private function exigirTabelasEmUso(array $pular): void
    {
        foreach (self::TABELAS_EM_USO as $tabela) {
            if (! isset($this->colunasDestino[$tabela])) {
                throw new ImportacaoRecusada("A tabela {$tabela} não existe no Postgres: as migrations rodaram?");
            }

            if (in_array($tabela, $pular, true)) {
                throw new ImportacaoRecusada("A tabela {$tabela} não pode ficar de fora: é ela que diz se o Postgres já recebeu os dados.");
            }
        }
    }

    /**
     * O destino ja recebeu os dados (uma rede ou um usuario)? Nao precisa da origem: o
     * comando pergunta isto antes de exigir o arquivo, para que um deploy depois da troca
     * — com a variavel ainda definida e o arquivo ja removido — nao derrube o container.
     * Sem as tabelas (migrations que nao rodaram), o destino nao esta em uso; a
     * importacao recusa adiante, em exigirTabelasEmUso().
     */
    public static function destinoEmUso(Connection $destino): bool
    {
        if ($destino->getDriverName() !== 'pgsql') {
            throw new ImportacaoRecusada('O banco de destino precisa ser Postgres.');
        }

        $schema = $destino->getSchemaBuilder();

        foreach (self::TABELAS_EM_USO as $tabela) {
            if ($schema->hasTable($tabela) && $destino->table($tabela)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mesmo schema = as mesmas migrations rodadas nos dois lados.
     */
    private function exigirMesmasMigrations(): void
    {
        $tabela = self::tabelaDeMigrations();

        if ($this->origem->table('sqlite_master')->where('type', 'table')->where('name', $tabela)->doesntExist()) {
            throw new ImportacaoRecusada("O arquivo não tem a tabela {$tabela}: não parece um banco do Meu Negócio.");
        }

        $origem = $this->origem->table($tabela)->pluck('migration')->sort()->values()->all();
        $destino = $this->destino->table($tabela)->pluck('migration')->sort()->values()->all();

        $soNaOrigem = array_diff($origem, $destino);
        $soNoDestino = array_diff($destino, $origem);

        if ($soNaOrigem !== [] || $soNoDestino !== []) {
            throw new ImportacaoRecusada(sprintf(
                'Os dois bancos não estão nas mesmas migrations. Só no SQLite: %s. Só no Postgres: %s.',
                $soNaOrigem === [] ? 'nenhuma' : implode(', ', $soNaOrigem),
                $soNoDestino === [] ? 'nenhuma' : implode(', ', $soNoDestino),
            ));
        }
    }

    private static function tabelaDeMigrations(): string
    {
        $config = config('database.migrations');

        return is_array($config) ? ($config['table'] ?? 'migrations') : ($config ?: 'migrations');
    }

    /**
     * @param  list<string>  $pular
     * @return list<string>
     */
    private function tabelasACopiar(array $pular): array
    {
        $daOrigem = collect($this->origem->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))
            ->pluck('name')
            ->all();

        $tabelas = collect($daOrigem)
            ->reject(fn (string $tabela) => in_array($tabela, $pular, true))
            ->sort()
            ->values()
            ->all();

        $faltando = array_diff($tabelas, array_keys($this->colunasDestino));

        if ($faltando !== []) {
            throw new ImportacaoRecusada('Tabelas que não existem no Postgres: '.implode(', ', $faltando).'.');
        }

        // Meu Negocio: uma tabela so do Postgres nao seria copiada nem esvaziada.
        $soNoDestino = array_diff(array_keys($this->colunasDestino), $daOrigem, $pular);

        if ($soNoDestino !== []) {
            throw new ImportacaoRecusada('Tabelas que só existem no Postgres: '.implode(', ', $soNoDestino).'.');
        }

        return $tabelas;
    }

    /**
     * Meu Negocio: um SQLite sem nenhuma rede (arquivo vazio, de outro ambiente, caminho
     * errado) nao tem o que importar — e copiar "nada" esvaziaria os planos do Postgres.
     */
    private function exigirRedesNaOrigem(): void
    {
        if ($this->origem->table('redes')->doesntExist()) {
            throw new ImportacaoRecusada('O SQLite não tem nenhuma rede: confira o arquivo.');
        }
    }

    /**
     * As colunas dos dois lados precisam ser as mesmas, e de tipos que o importador sabe
     * conferir.
     *
     * @param  list<string>  $tabelas
     * @return array<string, array{colunas: list<string>, ordem: list<string>}>
     */
    private function conferirColunas(array $tabelas): array
    {
        $leitura = [];
        $problemas = [];

        foreach ($tabelas as $tabela) {
            // `xinfo` com hidden = 0: as colunas geradas do SQLite ficam de fora (o
            // `select *` as traria, e o Postgres nao as tem).
            $info = collect($this->origem->select('select name, pk from pragma_table_xinfo(?) where hidden = 0', [$tabela]));
            $colunas = $info->pluck('name')->all();
            $doDestino = $this->colunasDestino[$tabela];

            foreach (array_diff($colunas, array_keys($doDestino)) as $coluna) {
                $problemas[] = "{$tabela}.{$coluna} não existe no Postgres";
            }

            // Meu Negocio: coluna so do Postgres entraria com o padrao, calada.
            foreach (array_diff(array_keys($doDestino), $colunas) as $coluna) {
                $problemas[] = "{$tabela}.{$coluna} não existe no SQLite";
            }

            foreach ($doDestino as $coluna => $definicao) {
                if (! isset(self::TIPOS[$definicao['tipo']])) {
                    $problemas[] = "{$tabela}.{$coluna} tem um tipo que o importador não confere ({$definicao['tipo']})";
                }

                if ($definicao['sempre_gerada']) {
                    $problemas[] = "{$tabela}.{$coluna} é GENERATED ALWAYS e recusa o id da origem";
                }
            }

            $leitura[$tabela] = [
                'colunas' => $colunas,
                // Pela chave primaria; `rowid` so sem ela (uma tabela WITHOUT ROWID nao o tem).
                'ordem' => $info->where('pk', '>', 0)->sortBy('pk')->pluck('name')->values()->all() ?: ['rowid'],
            ];
        }

        if ($problemas !== []) {
            throw new ImportacaoRecusada("O schema dos dois bancos não bate:\n- ".implode("\n- ", $problemas));
        }

        return $leitura;
    }

    /**
     * @param  list<string>  $tabelas
     * @param  list<string>  $pular
     * @return list<array{table: string, column: string, references: string}>
     */
    private function chavesEstrangeiras(array $tabelas, array $pular): array
    {
        $linhas = $this->destino->select(
            'select cl.relname as "table", att.attname as "column", fcl.relname as "references"
               from pg_constraint con
               join pg_class cl on cl.oid = con.conrelid
               join pg_class fcl on fcl.oid = con.confrelid
               join pg_namespace ns on ns.oid = cl.relnamespace
               join lateral unnest(con.conkey) as k(attnum) on true
               join pg_attribute att on att.attrelid = cl.oid and att.attnum = k.attnum
              where con.contype = \'f\' and ns.nspname = current_schema()'
        );

        // Meu Negocio: copiar uma tabela que aponta para uma pulada ligaria as linhas
        // copiadas as do Postgres pelo id — que pode ser outro (ex.: `empresas.plano_id`
        // com `planos` pulada trocaria a licenca de cada empresa, calada).
        $paraPuladas = collect($linhas)
            ->filter(fn (object $fk) => in_array($fk->table, $tabelas, true) && in_array($fk->references, $pular, true))
            ->map(fn (object $fk) => "{$fk->table}.{$fk->column} aponta para {$fk->references}")
            ->unique()
            ->values()
            ->all();

        if ($paraPuladas !== []) {
            throw new ImportacaoRecusada('Tabelas copiadas apontam para tabelas que ficaram de fora: '.implode('; ', $paraPuladas).'.');
        }

        return collect($linhas)
            ->filter(fn (object $fk) => in_array($fk->table, $tabelas, true) && in_array($fk->references, $tabelas, true))
            ->map(fn (object $fk) => ['table' => (string) $fk->table, 'column' => (string) $fk->column, 'references' => (string) $fk->references])
            ->values()
            ->all();
    }

    /**
     * A ordem de copia: cada tabela depois das que ela referencia. Uma autorreferencia,
     * ou um ciclo, e quebrado adiando colunas anulaveis. (Numa autorreferencia o Postgres
     * so confere a chave no fim de cada INSERT; o problema e a referencia cair num lote
     * posterior.)
     *
     * @param  list<string>  $tabelas
     * @param  list<array{table: string, column: string, references: string}>  $chaves
     * @return array{0: list<string>, 1: array<string, list<string>>}
     */
    private function ordemDeInsercao(array $tabelas, array $chaves): array
    {
        $dependencias = array_fill_keys($tabelas, []);
        $adiadas = [];

        foreach ($chaves as $fk) {
            if ($fk['table'] === $fk['references']) {
                $adiadas[$fk['table']][] = $this->adiavel($fk['table'], $fk['column']);

                continue;
            }

            $dependencias[$fk['table']][$fk['references']][] = $fk['column'];
        }

        $ordem = [];
        $restantes = $tabelas;

        while ($restantes !== []) {
            $prontas = array_values(array_filter(
                $restantes,
                fn (string $tabela) => array_diff(array_keys($dependencias[$tabela]), $ordem) === [],
            ));

            if ($prontas === []) {
                // Ciclo: a primeira tabela que consegue adiar o que ainda falta.
                $tabela = $this->quebrarCiclo($restantes, $dependencias, $ordem);
                $adiadas[$tabela] ??= [];

                foreach ($dependencias[$tabela] as $referencia => $colunas) {
                    if (! in_array($referencia, $ordem, true)) {
                        array_push($adiadas[$tabela], ...array_map(fn (string $coluna) => $this->adiavel($tabela, $coluna), $colunas));
                        unset($dependencias[$tabela][$referencia]);
                    }
                }

                $prontas = [$tabela];
            }

            foreach ($prontas as $tabela) {
                $ordem[] = $tabela;
            }

            $restantes = array_values(array_diff($restantes, $prontas));
        }

        return [$ordem, $adiadas];
    }

    /**
     * @param  list<string>  $restantes
     * @param  array<string, array<string, list<string>>>  $dependencias
     * @param  list<string>  $ordem
     */
    private function quebrarCiclo(array $restantes, array $dependencias, array $ordem): string
    {
        foreach ($restantes as $tabela) {
            // So quem esta no ciclo: uma tabela que apenas depende dele espera.
            if (! $this->estaEmCiclo($tabela, $dependencias, $ordem)) {
                continue;
            }

            $colunasPendentes = collect($dependencias[$tabela])
                ->reject(fn (array $colunas, string $referencia) => in_array($referencia, $ordem, true))
                ->flatten();

            if ($colunasPendentes->every(fn (string $coluna) => $this->colunasDestino[$tabela][$coluna]['nulavel'])) {
                return $tabela;
            }
        }

        throw new ImportacaoRecusada('Ciclo de chaves estrangeiras sem coluna anulável para adiar: '.implode(', ', $restantes).'.');
    }

    /**
     * @param  array<string, array<string, list<string>>>  $dependencias
     * @param  list<string>  $ordem
     */
    private function estaEmCiclo(string $tabela, array $dependencias, array $ordem): bool
    {
        $pilha = array_keys($dependencias[$tabela]);
        $vistas = [];

        while ($pilha !== []) {
            $atual = array_pop($pilha);

            if ($atual === $tabela) {
                return true;
            }

            if (isset($vistas[$atual]) || in_array($atual, $ordem, true)) {
                continue;
            }

            $vistas[$atual] = true;
            array_push($pilha, ...array_keys($dependencias[$atual]));
        }

        return false;
    }

    private function adiavel(string $tabela, string $coluna): string
    {
        if (! $this->colunasDestino[$tabela][$coluna]['nulavel']) {
            throw new ImportacaoRecusada("A coluna {$tabela}.{$coluna} entra num ciclo de chaves estrangeiras e não aceita vazio.");
        }

        return $coluna;
    }

    // =========================================================================
    // A copia (dentro da transacao)
    // =========================================================================

    /**
     * Meu Negocio: confere de novo, agora com as tabelas travadas, que ninguem gravou
     * uma rede ou um usuario desde a primeira conferencia — o TRUNCATE a seguir apagaria.
     */
    private function travarDestinoNovo(): void
    {
        $grammar = $this->destino->getQueryGrammar();
        $tabelas = implode(', ', array_map(fn (string $tabela) => $grammar->wrapTable($tabela), self::TABELAS_EM_USO));

        $this->destino->statement("lock table {$tabelas} in access exclusive mode");

        if (self::destinoEmUso($this->destino)) {
            throw new ImportacaoRecusada('O Postgres recebeu uma rede ou um usuário durante a importação.');
        }
    }

    /**
     * Meu Negocio: tira o que a migration dos planos e o seed gravaram. Transacional no
     * Postgres: se a copia falhar, as linhas voltam.
     *
     * @param  list<string>  $tabelas
     */
    private function esvaziar(array $tabelas): void
    {
        $grammar = $this->destino->getQueryGrammar();
        $lista = implode(', ', array_map(fn (string $tabela) => $grammar->wrapTable($tabela), $tabelas));

        $this->destino->statement("truncate table {$lista} restart identity cascade");
    }

    /**
     * @param  array{colunas: list<string>, ordem: list<string>}  $leitura
     * @param  list<string>  $adiadas
     * @return array<int|string, array<string, mixed>> os valores adiados, pela chave primaria
     */
    private function copiarTabela(string $tabela, array $leitura, array $adiadas): array
    {
        $definicoes = $this->colunasDestino[$tabela];
        $chavePrimaria = $adiadas === [] ? null : $this->chavePrimaria($tabela);
        $temId = isset($definicoes['id']);
        $tamanhoDoLote = max(1, min(self::LOTE, intdiv(self::PARAMETROS_POR_COMANDO, max(1, count($leitura['colunas'])))));

        $pendentes = [];
        $erros = [];
        $posicao = 0;

        $consulta = $this->origem->table($tabela)->select($leitura['colunas']);

        foreach ($leitura['ordem'] as $coluna) {
            $consulta->orderBy($coluna);
        }

        $consulta->chunk($tamanhoDoLote, function ($linhas) use ($tabela, $definicoes, $adiadas, $chavePrimaria, $temId, &$pendentes, &$erros, &$posicao): void {
            $lote = [];
            $nomes = [];

            foreach ($linhas as $linha) {
                $posicao++;
                $dados = (array) $linha;
                // So o id (ou a posicao): o resto da linha pode ser dado pessoal.
                $nome = $temId && is_int($dados['id'] ?? null) ? "id {$dados['id']}" : "linha {$posicao}";
                $defeitos = [];

                foreach ($dados as $coluna => $valor) {
                    try {
                        $dados[$coluna] = $this->valorParaOPostgres($definicoes[$coluna], $valor);
                    } catch (UnexpectedValueException $e) {
                        $defeitos[] = "{$nome}, coluna {$coluna}: {$e->getMessage()}";
                    }
                }

                if ($defeitos !== []) {
                    array_push($erros, ...$defeitos);

                    continue;
                }

                foreach ($adiadas as $coluna) {
                    if (($dados[$coluna] ?? null) !== null) {
                        $pendentes[$dados[$chavePrimaria]][$coluna] = $dados[$coluna];
                        $dados[$coluna] = null;
                    }
                }

                $lote[] = $dados;
                $nomes[] = $nome;
            }

            // Com defeito na tabela, so continua lendo para listar todos de uma vez.
            if ($erros === [] && $lote !== []) {
                $this->inserirLote($tabela, $lote, $nomes);
            }
        });

        if ($erros !== []) {
            $listados = array_slice($erros, 0, self::ERROS_LISTADOS);
            $resto = count($erros) - count($listados);

            throw new ImportacaoRecusada(sprintf(
                "Valores de %s que o Postgres não aceitaria:\n- %s%s",
                $tabela,
                implode("\n- ", $listados),
                $resto > 0 ? "\n- e mais {$resto}" : '',
            ));
        }

        return $pendentes;
    }

    /**
     * Meu Negocio: confere (e, quando preciso, ajusta) um valor do SQLite para a coluna
     * do Postgres. A mensagem da recusa nunca leva o valor.
     *
     * @param  array{tipo: string, nulavel: bool, sequencia: bool, sempre_gerada: bool, tamanho: int|null}  $definicao
     *
     * @throws UnexpectedValueException
     */
    private function valorParaOPostgres(array $definicao, mixed $valor): mixed
    {
        if ($valor === null) {
            return null;
        }

        return match (self::TIPOS[$definicao['tipo']]) {
            'inteiro' => is_int($valor) || (is_string($valor) && preg_match('/^-?\d+$/', $valor) === 1)
                ? $valor
                : throw new UnexpectedValueException('não é um número inteiro'),
            // O float do SQLite vai como o PHP o escreve (79.9, 0.3) e o Postgres arredonda
            // na escala da coluna — o mesmo arredondamento do cast `decimal:2` do app.
            'decimal' => is_int($valor) || (is_float($valor) && is_finite($valor)) || (is_string($valor) && is_numeric($valor))
                ? $valor
                : throw new UnexpectedValueException('não é um número'),
            // O SQLite guarda 0/1. Vai como inteiro (o Laravel binda booleano assim) e o
            // Postgres o aceita numa coluna boolean; outro numero, nao.
            'booleano' => in_array($valor, [0, 1, '0', '1'], true)
                ? (int) $valor
                : throw new UnexpectedValueException('booleano que não é 0 nem 1'),
            'texto' => $this->texto($valor, $definicao['tamanho']),
            'data', 'data_hora' => $this->comFormato($valor, self::FORMATO_DATA, 'data fora do formato AAAA-MM-DD [HH:MM:SS]'),
            'hora' => $this->comFormato($valor, self::FORMATO_HORA, 'hora fora do formato HH:MM[:SS]'),
            'json' => json_validate($this->texto($valor, null))
                ? $valor
                : throw new UnexpectedValueException('JSON inválido'),
            // Sem `default`: tipo fora de TIPOS ja foi recusado em conferirColunas().
            'uuid' => $this->comFormato($valor, self::FORMATO_UUID, 'uuid inválido'),
        };
    }

    /**
     * @throws UnexpectedValueException
     */
    private function texto(mixed $valor, ?int $tamanho): string
    {
        if (is_int($valor)) {
            $valor = (string) $valor;
        }

        if (! is_string($valor)) {
            throw new UnexpectedValueException('não é texto');
        }

        if (! mb_check_encoding($valor, 'UTF-8')) {
            throw new UnexpectedValueException('byte inválido para UTF-8');
        }

        // O Postgres nao guarda o byte nulo, e o driver cortaria o texto ali, calado.
        if (str_contains($valor, "\0")) {
            throw new UnexpectedValueException('caractere nulo no texto');
        }

        if ($tamanho !== null && mb_strlen($valor, 'UTF-8') > $tamanho) {
            throw new UnexpectedValueException("texto maior do que os {$tamanho} caracteres da coluna");
        }

        return $valor;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function comFormato(mixed $valor, string $formato, string $motivo): string
    {
        if (! is_string($valor) || preg_match($formato, $valor) !== 1) {
            throw new UnexpectedValueException($motivo);
        }

        return $valor;
    }

    /**
     * Grava um lote num savepoint. Se o Postgres recusar, acha a linha recusada (uma por
     * vez, cada uma no seu savepoint) e diz qual e — sem o erro do banco, que traz os
     * valores da linha.
     *
     * @param  list<array<string, mixed>>  $lote
     * @param  list<string>  $nomes
     */
    private function inserirLote(string $tabela, array $lote, array $nomes): void
    {
        try {
            $this->destino->transaction(fn () => $this->destino->table($tabela)->insert($lote));

            return;
        } catch (PDOException) {
            // Segue para achar a linha.
        }

        foreach ($lote as $i => $linha) {
            try {
                $this->destino->transaction(fn () => $this->destino->table($tabela)->insert($linha));
            } catch (PDOException $e) {
                throw new ImportacaoRecusada("O Postgres recusou {$tabela}, {$nomes[$i]}: {$this->motivo($e)}.");
            }
        }

        throw new ImportacaoRecusada("O Postgres recusou um lote de {$tabela}, mas nenhuma linha sozinha.");
    }

    /**
     * Pega a familia toda (`QueryException`, `DeadlockException`...): o Laravel troca a
     * primeira pela segunda quando a mensagem tem "deadlock detected" ou "database is
     * locked" em qualquer valor do lote — e nenhuma das duas mensagens pode sair.
     */
    private function motivo(PDOException $e): string
    {
        $anterior = $e->getPrevious();
        $info = $e->errorInfo ?? ($anterior instanceof PDOException ? $anterior->errorInfo : null);
        $estado = (string) ($info[0] ?? 'desconhecido');

        return (self::MOTIVOS_DO_POSTGRES[$estado] ?? 'erro do banco')." (SQLSTATE {$estado})";
    }

    private function chavePrimaria(string $tabela): string
    {
        $colunas = collect($this->destino->select(
            'select a.attname from pg_index i
               join pg_attribute a on a.attrelid = i.indrelid and a.attnum = any(i.indkey)
              where i.indrelid = ?::regclass and i.indisprimary',
            [$this->destino->getQueryGrammar()->wrapTable($tabela)],
        ))->pluck('attname');

        if ($colunas->count() !== 1) {
            throw new ImportacaoRecusada("A tabela {$tabela} precisa de uma chave primária simples para adiar colunas.");
        }

        return (string) $colunas->first();
    }

    /**
     * @param  array<string, array<int|string, array<string, mixed>>>  $pendentes
     */
    private function preencherColunasAdiadas(array $pendentes): void
    {
        foreach ($pendentes as $tabela => $linhas) {
            if ($linhas === []) {
                continue;
            }

            $chavePrimaria = $this->chavePrimaria($tabela);

            foreach ($linhas as $chave => $valores) {
                try {
                    $this->destino->transaction(fn () => $this->destino->table($tabela)->where($chavePrimaria, $chave)->update($valores));
                } catch (PDOException $e) {
                    $colunas = implode(', ', array_keys($valores));

                    throw new ImportacaoRecusada("O Postgres recusou {$tabela}, {$chavePrimaria} {$chave}, ao preencher {$colunas}: {$this->motivo($e)}.");
                }
            }
        }
    }

    /**
     * As linhas entram com o id de origem; a sequencia precisa seguir do maior.
     *
     * @param  list<string>  $tabelas
     */
    private function acertarSequencias(array $tabelas): void
    {
        $grammar = $this->destino->getQueryGrammar();

        foreach ($tabelas as $tabela) {
            foreach ($this->colunasDestino[$tabela] as $coluna => $definicao) {
                if (! $definicao['sequencia']) {
                    continue;
                }

                // Meu Negocio: a sequencia pelo dono, nao pelo nome — `redes` herdou a
                // `contas_id_seq` da tabela renomeada. Sem ela, recusa (o build-os
                // passaria um NULL ao setval, que nao faz nada, calado).
                $sequencia = $this->destino->selectOne(
                    'select pg_get_serial_sequence(?, ?) as nome',
                    [$grammar->wrapTable($tabela), $coluna],
                )?->nome;

                if (! is_string($sequencia) || $sequencia === '') {
                    throw new ImportacaoRecusada("Não achei a sequência de {$tabela}.{$coluna}.");
                }

                $this->destino->selectOne(
                    sprintf(
                        'select setval(?::regclass, coalesce((select max(%s) from %s), 0) + 1, false)',
                        $grammar->wrap($coluna),
                        $grammar->wrapTable($tabela),
                    ),
                    [$sequencia],
                );
            }
        }
    }

    /**
     * @param  list<string>  $tabelas
     * @return array<string, int>
     */
    private function conferirContagens(array $tabelas): array
    {
        $contagens = [];

        foreach ($tabelas as $tabela) {
            $origem = $this->origem->table($tabela)->count();
            $destino = $this->destino->table($tabela)->count();

            if ($origem !== $destino) {
                throw new ImportacaoRecusada("Contagem diferente em {$tabela}: {$origem} no SQLite, {$destino} no Postgres.");
            }

            $contagens[$tabela] = $destino;
        }

        ksort($contagens);

        return $contagens;
    }
}
