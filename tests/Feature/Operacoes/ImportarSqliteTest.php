<?php

declare(strict_types=1);

namespace Tests\Feature\Operacoes;

use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Support\Banco\ImportadorDoSqlite;
use Closure;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, RedeFactory, UsuarioFactory};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\{ConfigurationUrlParser, Str};
use Illuminate\Support\Facades\{Artisan, DB};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Importador do SQLite de producao para o Postgres (ADR-0027, Etapa 1).
 *
 * Destino: o Postgres da suite, dentro da transacao do RefreshDatabase — o importador
 * abre a dele como savepoint, e o TRUNCATE (transacional no Postgres) volta junto no
 * fim de cada teste. Origem: um SQLite em arquivo temporario com as mesmas migrations,
 * populado pelos factories com o SQLite como banco padrao.
 */
class ImportarSqliteTest extends TestCase
{
    use RefreshDatabase;

    private const SEMENTE = 'importacao_semente';

    private const LEITURA = 'importacao_leitura';

    /** Conteudo "pessoal" posto na linha defeituosa: nunca pode aparecer na saida. */
    private const SIGILOSO = 'Fulana Sigilosa';

    private static ?string $modelo = null;

    private string $origem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->origem = $this->sqliteMigrado();
    }

    protected function tearDown(): void
    {
        DB::purge(self::LEITURA);
        DB::purge(self::SEMENTE);
        @unlink($this->origem);

        parent::tearDown();
    }

    // =========================================================================
    // A copia
    // =========================================================================

    public function test_copia_todas_as_tabelas_com_as_mesmas_contagens(): void
    {
        $this->popularOrigem();

        $this->assertImportou();

        $tabelas = $this->tabelasDaOrigem();
        $this->assertContains('clientes', $tabelas);
        $this->assertContains('activity_log', $tabelas);

        foreach ($tabelas as $tabela) {
            $this->assertSame($this->origem()->table($tabela)->count(), DB::table($tabela)->count(), "contagem de {$tabela}");
        }

        // Nao e so a contagem: cada linha de cada tabela chega com os mesmos valores.
        foreach ($tabelas as $tabela) {
            $this->assertSame($this->linhasNormalizadas($this->origem(), $tabela), $this->linhasNormalizadas(DB::connection(), $tabela), "conteudo de {$tabela}");
        }
    }

    public function test_tipos_do_sqlite_chegam_com_o_mesmo_valor(): void
    {
        $ids = $this->popularOrigem();
        $this->assertSame(1, $this->origem()->table('redes')->where('id', $ids['rede'])->value('exigir_2fa'));
        $this->assertSame(0, $this->origem()->table('usuarios')->where('id', $ids['naoAtende'])->value('atende'));

        $this->assertImportou();

        // Booleanos: o SQLite guarda 0/1; o Postgres tem boolean de verdade.
        $this->assertTrue(Rede::find($ids['rede'])->exigir_2fa);
        $this->assertFalse(Rede::find($ids['outraRede'])->exigir_2fa);
        $this->assertTrue(Usuario::find($ids['admin'])->atende);
        $this->assertFalse(Usuario::find($ids['naoAtende'])->atende);
        $this->assertSame(1, DB::table('usuarios')->where('atende', true)->where('id', $ids['admin'])->count());

        // Coluna date: o SQLite tinha a hora que o cast escreveu; o Postgres guarda a data,
        // que e o que o cast `date` do model sempre mostrou.
        $this->assertSame('2027-01-03 15:53:51', $this->origem()->table('empresas')->where('id', $ids['empresa'])->value('trial_expira_em'));
        $this->assertSame('2027-01-03', DB::table('empresas')->where('id', $ids['empresa'])->value('trial_expira_em'));
        $this->assertSame('2027-01-03', Empresa::find($ids['empresa'])->trial_expira_em->toDateString());
        // Data e hora (timestamp) chega inteira.
        $this->assertSame('2026-12-19 10:11:12', DB::table('usuarios')->where('id', $ids['admin'])->value('email_verified_at'));

        // Dinheiro: os centavos chegam iguais, inclusive o de um REAL do SQLite (0.1 + 0.2).
        $pagamento = DB::table('pagamentos')->where('id', $ids['pagamento'])->first();
        $this->assertSame('1234.56', $pagamento->valor_total);
        $this->assertSame('0.10', $pagamento->desconto);
        $this->assertSame('79.90', $pagamento->acrescimo);
        $this->assertSame('0.30', DB::table('pagamentos')->where('id', $ids['pagamentoReal'])->value('valor_total'));

        // JSON e uuid da auditoria.
        $atividade = Activity::find($ids['atividade']);
        $this->assertSame($ids['propriedades'], DB::table('activity_log')->where('id', $ids['atividade'])->value('properties'));
        $this->assertSame('Sessão da Érica', $atividade->properties['attributes']['descricao'] ?? null);
        $this->assertSame($ids['lote'], $atividade->batch_uuid);

        // Hora (time) do expediente: `08:30` vira `08:30:00`, que o model ja normaliza.
        $this->assertSame('08:30:00', DB::table('horarios_atendimento')->where('id', $ids['horario'])->value('hora_inicio'));
    }

    public function test_autorreferencia_e_ciclo_sao_preenchidos_no_fim(): void
    {
        // O esquema do Meu Negocio nao tem ciclo nem autorreferencia hoje; o algoritmo
        // do build-os fica (uma migration futura pode criar um) e e provado aqui com
        // tabelas de exemplo nos dois bancos. 501 itens: a referencia do primeiro cai no
        // lote seguinte, e o Postgres confere a chave no fim de cada INSERT.
        $this->popularOrigem();

        $sqlite = $this->origem();
        $sqlite->statement('create table itens_legados (id integer primary key, nome varchar not null, pai_id integer null references itens_legados(id))');
        $sqlite->statement('create table lados_a (id integer primary key, b_id integer null references lados_b(id))');
        $sqlite->statement('create table lados_b (id integer primary key, a_id integer not null references lados_a(id))');
        $sqlite->statement('PRAGMA foreign_keys = OFF');
        foreach (array_chunk(range(1, 501), 100) as $faixa) {
            $sqlite->table('itens_legados')->insert(array_map(fn (int $id) => ['id' => $id, 'nome' => "item {$id}", 'pai_id' => null], $faixa));
        }
        $sqlite->table('itens_legados')->where('id', 1)->update(['pai_id' => 501]);
        $sqlite->table('lados_a')->insert(['id' => 1, 'b_id' => 1]);
        $sqlite->table('lados_b')->insert(['id' => 1, 'a_id' => 1]);

        DB::statement('create table itens_legados (id bigserial primary key, nome varchar(255) not null, pai_id bigint null references itens_legados(id))');
        DB::statement('create table lados_a (id bigserial primary key, b_id bigint null)');
        DB::statement('create table lados_b (id bigserial primary key, a_id bigint not null references lados_a(id))');
        DB::statement('alter table lados_a add foreign key (b_id) references lados_b(id)');

        $this->assertImportou();

        $this->assertSame(501, DB::table('itens_legados')->where('id', 1)->value('pai_id'));
        $this->assertSame(1, DB::table('lados_a')->where('id', 1)->value('b_id'));
        $this->assertSame(1, DB::table('lados_b')->where('id', 1)->value('a_id'));
        $this->assertSame(502, DB::table('itens_legados')->insertGetId(['nome' => 'novo']));
    }

    public function test_sequencias_seguem_do_maior_id(): void
    {
        $ids = $this->naOrigem(function (): array {
            $contexto = $this->criarRede('origem');
            $clientes = ClienteFactory::new()->count(5)->create(['rede_id' => $contexto['rede']->id]);
            // Buraco nos ids: a sequencia segue do maior, nao da contagem.
            $clientes->take(3)->each->forceDelete();

            return [
                'rede' => $contexto['rede']->id,
                'maiorCliente' => (int) $clientes->last()->id,
                'maiorUsuario' => (int) $contexto['usuario']->id,
            ];
        });

        $this->assertImportou();

        $cliente = ClienteFactory::new()->create(['rede_id' => $ids['rede']]);
        $this->assertSame($ids['maiorCliente'] + 1, $cliente->id);

        // `redes` herdou a sequencia `contas_id_seq` da tabela renomeada: tambem acertada.
        $rede = RedeFactory::new()->create();
        $this->assertSame($ids['rede'] + 1, $rede->id);

        $usuario = UsuarioFactory::new()->create(['rede_id' => $ids['rede'], 'empresa_id' => Empresa::where('rede_id', $ids['rede'])->value('id')]);
        $this->assertSame($ids['maiorUsuario'] + 1, $usuario->id);
    }

    public function test_pula_cache_sessoes_e_fila(): void
    {
        $this->popularOrigem();

        $agora = time();
        $sqlite = $this->origem();
        $sqlite->table('sessions')->insert(['id' => 'sessao', 'payload' => 'x', 'last_activity' => $agora]);
        $sqlite->table('cache')->insert(['key' => 'chave', 'value' => 'v', 'expiration' => $agora + 60]);
        $sqlite->table('cache_locks')->insert(['key' => 'trava', 'owner' => 'dono', 'expiration' => $agora + 60]);
        $sqlite->table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $agora, 'created_at' => $agora]);
        $sqlite->table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x']);
        $sqlite->table('job_batches')->insert(['id' => 'lote', 'name' => 'n', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => $agora]);

        // O que o Postgres ja tem nessas tabelas tambem nao e tocado (nem esvaziado).
        DB::table('cache')->insert(['key' => 'do-postgres', 'value' => 'v', 'expiration' => $agora + 60]);

        $this->assertImportou();

        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(['do-postgres'], DB::table('cache')->pluck('key')->all());
        $this->assertSame(0, DB::table('cache_locks')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('job_batches')->count());
        $this->assertGreaterThan(0, DB::table('clientes')->count());
    }

    // =========================================================================
    // Destino: novo (so migrations e seed) x ja em uso
    // =========================================================================

    public function test_destino_com_linhas_de_migration_e_seed_e_substituido(): void
    {
        // O Postgres como no deploy da troca: os planos da migration e o seed de um
        // deploy anterior — com ids diferentes dos da origem.
        Permission::create(['name' => 'so.no.postgres', 'guard_name' => 'web']);
        $this->seed(DatabaseSeeder::class);

        $ids = $this->naOrigem(function (): array {
            $contexto = $this->criarRede('origem');
            $recepcao = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
            Role::findByName('Recepcao')->givePermissionTo('cliente.ver');
            // A producao com um valor que nao e o da migration.
            DB::table('planos')->where('slug', 'pro')->update(['preco_por_licenca' => 99.90]);

            return ['recepcao' => $recepcao->id];
        });
        // O cache do spatie com as permissoes do Postgres de antes (outros ids, sem o
        // papel Recepcao), como num processo que ja as tivesse carregado.
        app(PermissionRegistrar::class)->getPermissions();

        $this->assertImportou();

        $sqlite = $this->origem();
        $this->assertEquals($sqlite->table('planos')->orderBy('id')->pluck('slug', 'id')->all(), DB::table('planos')->orderBy('id')->pluck('slug', 'id')->all());
        $this->assertSame('99.90', DB::table('planos')->where('slug', 'pro')->value('preco_por_licenca'));
        $this->assertEquals($sqlite->table('permissions')->orderBy('id')->pluck('name', 'id')->all(), DB::table('permissions')->orderBy('id')->pluck('name', 'id')->all());
        $this->assertEquals($sqlite->table('roles')->orderBy('id')->pluck('name', 'id')->all(), DB::table('roles')->orderBy('id')->pluck('name', 'id')->all());
        $this->assertFalse(DB::table('permissions')->where('name', 'so.no.postgres')->exists());

        // O comando limpou o cache do spatie: o papel que so existe na origem ja vale.
        $this->assertTrue(Usuario::find($ids['recepcao'])->can('cliente.ver'));

        // E o seed, que roda depois da importacao no deploy, nao colide com os ids copiados.
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($sqlite->table('permissions')->count(), DB::table('permissions')->count());
        $this->assertSame($sqlite->table('planos')->count(), DB::table('planos')->count());
    }

    public function test_nao_faz_nada_quando_o_destino_ja_tem_redes_ou_usuarios(): void
    {
        $this->popularOrigem();
        $redeDoPostgres = RedeFactory::new()->create();
        // Nem confere as migrations: com o destino em uso, um deploy com migration nova
        // (que so rodou no Postgres) nao pode derrubar o container.
        $this->origem()->table('migrations')->orderByDesc('id')->limit(1)->delete();

        $this->assertSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]));
        $this->assertStringContainsString('nada foi importado', Artisan::output());

        $this->assertSame([$redeDoPostgres->id], DB::table('redes')->pluck('id')->all());
        $this->assertSame(0, DB::table('usuarios')->count());
        $this->assertSame(0, DB::table('clientes')->count());
    }

    public function test_rodar_duas_vezes_nao_duplica(): void
    {
        $this->popularOrigem();
        $this->assertImportou();
        $antes = $this->contagens(['redes', 'usuarios', 'clientes', 'pagamentos', 'permissions', 'activity_log']);

        $this->assertSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]));
        $this->assertStringContainsString('nada foi importado', Artisan::output());

        $this->assertSame($antes, $this->contagens(array_keys($antes)));
    }

    // =========================================================================
    // Recusas: nada e gravado
    // =========================================================================

    public function test_recusa_quando_as_migrations_sao_diferentes(): void
    {
        $this->popularOrigem();
        $this->origem()->table('migrations')->orderByDesc('id')->limit(1)->delete();
        $planos = $this->planosDoDestino();

        $this->assertNotSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]));
        $this->assertStringContainsString('migrations', Artisan::output());

        $this->assertNadaFoiCopiado($planos);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: mixed, 3: string, 4: string}>
     */
    public static function linhasQueOPostgresNaoAceitaria(): array
    {
        // [tabela, coluna com defeito, valor, trecho da mensagem, coluna com o dado pessoal]
        return [
            'byte UTF-8 invalido' => ['clientes', 'observacoes', "Anotacao \xC3\x28 quebrada", 'UTF-8', 'nome'],
            'caractere nulo' => ['clientes', 'observacoes', "Anotacao\0escondida", 'caractere nulo', 'nome'],
            'texto maior que a coluna' => ['clientes', 'nome', str_repeat('Anotacao ', 30), '200 caracteres', 'observacoes'],
            'json invalido' => ['activity_log', 'properties', '{"Anotacao": "sem fim', 'JSON', 'description'],
            'booleano fora de 0 e 1' => ['usuarios', 'atende', 2, '0 nem 1', 'nome'],
            'data em outro formato' => ['empresas', 'trial_expira_em', '03/01/2027', 'data', 'nome'],
            // Estas duas so o Postgres pega: a linha e achada e o erro do banco (que traz
            // os valores) nao sai.
            'chave estrangeira orfa' => ['agendamentos', 'cliente_id', 999_999, '23503', 'observacoes'],
            'data que nao existe' => ['clientes', 'data_nascimento', '2026-02-30', '22008', 'nome'],
        ];
    }

    #[DataProvider('linhasQueOPostgresNaoAceitaria')]
    public function test_falha_no_meio_nao_deixa_nada_copiado(string $tabela, string $coluna, mixed $valor, string $motivo, string $colunaPessoal): void
    {
        $this->popularOrigem();
        $sqlite = $this->origem();
        $sqlite->statement('PRAGMA foreign_keys = OFF');
        $id = (int) $sqlite->table($tabela)->max('id');
        $sqlite->table($tabela)->where('id', $id)->update([$coluna => $valor, $colunaPessoal => self::SIGILOSO]);
        $planos = $this->planosDoDestino();

        $codigo = Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]);
        $saida = Artisan::output();

        $this->assertNotSame(0, $codigo, $saida);
        $this->assertStringContainsString($tabela, $saida);
        $this->assertStringContainsString("id {$id}", $saida);
        $this->assertStringContainsString($motivo, $saida);
        $this->assertStringContainsString('nada foi gravado', $saida);
        // A mensagem diz onde esta o problema, nunca o conteudo da linha.
        $this->assertStringNotContainsString(self::SIGILOSO, $saida);
        $this->assertStringNotContainsString('Anotacao', $saida);

        $this->assertNadaFoiCopiado($planos);
    }

    public function test_erro_do_banco_que_o_laravel_troca_por_deadlock_nao_imprime_a_linha(): void
    {
        // Com a frase "deadlock detected" em qualquer valor do lote, o Laravel troca a
        // QueryException por DeadlockException (que nao e QueryException) e a mensagem dela
        // traz o SQL com todos os valores. Nada disso pode chegar na saida.
        foreach (['deadlock detected', 'database is locked'] as $frase) {
            $this->popularOrigem();
            $sqlite = $this->origem();
            $sqlite->statement('PRAGMA foreign_keys = OFF');
            $id = (int) $sqlite->table('agendamentos')->max('id');
            $sqlite->table('agendamentos')->where('id', $id)->update([
                'cliente_id' => 999_999,
                'observacoes' => self::SIGILOSO.' '.$frase,
            ]);
            $planos = $this->planosDoDestino();

            $codigo = Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]);
            $saida = Artisan::output();

            $this->assertNotSame(0, $codigo, $saida);
            $this->assertStringContainsString('nada foi gravado', $saida);
            $this->assertStringContainsString('agendamentos', $saida);
            $this->assertStringNotContainsString(self::SIGILOSO, $saida, $frase);
            $this->assertStringNotContainsString($frase, $saida);
            $this->assertStringNotContainsString('insert into', strtolower($saida));
            $this->assertNadaFoiCopiado($planos);

            DB::purge(self::SEMENTE);
            DB::purge(self::LEITURA);
            @unlink($this->origem);
            $this->origem = $this->sqliteMigrado();
        }
    }

    public function test_excecao_inesperada_vira_mensagem_generica_so_com_a_classe(): void
    {
        // Um arquivo que nao e SQLite: a leitura da origem falha com excecao do banco, que
        // nao e do importador — sua mensagem (SQL, caminho) nao pode sair.
        file_put_contents($this->origem, str_repeat(self::SIGILOSO."\n", 50));

        $codigo = Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]);
        $saida = Artisan::output();

        $this->assertNotSame(0, $codigo, $saida);
        $this->assertStringContainsString('nada foi gravado', $saida);
        $this->assertStringContainsString('Erro inesperado (', $saida);
        $this->assertStringNotContainsString(self::SIGILOSO, $saida);
        $this->assertStringNotContainsString('select', strtolower($saida));
        $this->assertStringNotContainsString($this->origem, $saida);
    }

    public function test_view_no_schema_do_destino_nao_trava_a_importacao(): void
    {
        $this->popularOrigem();
        DB::statement('create view relatorio_externo as select id, nome from clientes');

        $this->assertImportou();
    }

    public function test_recusa_sqlite_sem_nenhuma_rede(): void
    {
        // Um arquivo errado (vazio, de outro ambiente) nao pode esvaziar o Postgres.
        $planos = $this->planosDoDestino();

        $this->assertNotSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]));
        $this->assertStringContainsString('nenhuma rede', Artisan::output());

        $this->assertNadaFoiCopiado($planos);
    }

    public function test_recusa_pular_tabela_que_outra_copiada_referencia(): void
    {
        // Pular `planos` deixaria `empresas.plano_id` apontando para os planos do
        // Postgres, que podem ter outros ids: a licenca de cada empresa trocaria calada.
        $this->popularOrigem();
        $planos = $this->planosDoDestino();

        $this->assertNotSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem, '--pular' => ['planos']]));
        $this->assertStringContainsString('planos', Artisan::output());

        $this->assertNadaFoiCopiado($planos);
    }

    public function test_recusa_pular_redes_ou_usuarios(): void
    {
        $this->popularOrigem();

        $this->assertNotSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem, '--pular' => ['usuarios']]));
        $this->assertStringContainsString('usuarios', Artisan::output());
        $this->assertSame(0, DB::table('redes')->count());
    }

    public function test_destino_novo_com_arquivo_que_nao_existe_falha(): void
    {
        // Na troca, o arquivo errado ou ausente derruba o deploy: subir com o banco
        // vazio receberia cadastros novos e a copia nunca mais rodaria.
        $planos = $this->planosDoDestino();
        $this->assertSame(0, DB::table('redes')->count());

        $this->assertNotSame(0, Artisan::call('banco:importar-sqlite', ['arquivo' => '/nao/existe.sqlite']));
        $this->assertStringContainsString('não encontrado', Artisan::output());

        $this->assertNadaFoiCopiado($planos);
    }

    public function test_destino_em_uso_sem_o_arquivo_nao_faz_nada(): void
    {
        // Depois da troca o arquivo (ou o volume) do SQLite sai — e a limpeza natural. Com
        // a variavel ainda definida, o deploy nao pode cair por falta dele: o Postgres ja
        // esta em uso e nao ha nada a importar.
        $rede = RedeFactory::new()->create();

        $codigo = Artisan::call('banco:importar-sqlite', ['arquivo' => '/nao/existe.sqlite']);
        $saida = Artisan::output();

        $this->assertSame(0, $codigo, $saida);
        $this->assertStringContainsString('nada foi importado', $saida);
        $this->assertSame([$rede->id], DB::table('redes')->pluck('id')->all());
    }

    // =========================================================================
    // A volta atras
    // =========================================================================

    public function test_conexao_sqlite_ignora_db_url(): void
    {
        // A volta da troca e DB_CONNECTION=sqlite com a DB_URL do Postgres ainda definida.
        // Se a conexao sqlite lesse a DB_URL, o Laravel trocaria o driver pelo da URL e a
        // "volta" continuaria no Postgres.
        $antes = [$_ENV['DB_URL'] ?? null, $_SERVER['DB_URL'] ?? null];
        $_ENV['DB_URL'] = $_SERVER['DB_URL'] = 'postgresql://usuario:senha@banco.exemplo:5432/meu_negocio';

        try {
            $sqlite = (require config_path('database.php'))['connections']['sqlite'];
            $pgsql = (require config_path('database.php'))['connections']['pgsql'];
        } finally {
            [$env, $server] = $antes;
            if ($env === null) {
                unset($_ENV['DB_URL']);
            } else {
                $_ENV['DB_URL'] = $env;
            }
            if ($server === null) {
                unset($_SERVER['DB_URL']);
            } else {
                $_SERVER['DB_URL'] = $server;
            }
        }

        $this->assertSame('sqlite', (new ConfigurationUrlParser)->parseConfiguration($sqlite)['driver']);
        // A conexao pgsql continua lendo a DB_URL: e por ela que a producao chega ao banco.
        $this->assertSame('banco.exemplo', (new ConfigurationUrlParser)->parseConfiguration($pgsql)['host']);
    }

    // =========================================================================
    // Apoio
    // =========================================================================

    /**
     * Um SQLite com o schema das migrations, criado uma vez por processo e copiado
     * por teste.
     */
    private function sqliteMigrado(): string
    {
        if (self::$modelo === null || ! is_file(self::$modelo)) {
            $modelo = sys_get_temp_dir().'/meu-negocio-importacao-modelo-'.getmypid().'.sqlite';
            @unlink($modelo);
            touch($modelo);
            config(['database.connections.importacao_modelo' => $this->conexaoSqlite($modelo)]);
            Artisan::call('migrate', ['--database' => 'importacao_modelo', '--force' => true]);
            DB::purge('importacao_modelo');
            register_shutdown_function(static fn () => @unlink($modelo));
            self::$modelo = $modelo;
        }

        $copia = (string) tempnam(sys_get_temp_dir(), 'meu-negocio-importacao-');
        copy(self::$modelo, $copia);

        return $copia;
    }

    /**
     * @return array<string, mixed>
     */
    private function conexaoSqlite(string $arquivo): array
    {
        return ['driver' => 'sqlite', 'database' => $arquivo, 'prefix' => '', 'foreign_key_constraints' => true];
    }

    /**
     * A origem para ler e mexer direto, sem trocar o banco padrao.
     */
    private function origem(): Connection
    {
        config(['database.connections.'.self::LEITURA => $this->conexaoSqlite($this->origem)]);

        return DB::connection(self::LEITURA);
    }

    /**
     * Roda o callback com o SQLite como banco padrao: models, factories, services e o
     * seed gravam nele.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function naOrigem(Closure $callback): mixed
    {
        $padrao = config('database.default');
        config(['database.connections.'.self::SEMENTE => $this->conexaoSqlite($this->origem)]);
        config(['database.default' => self::SEMENTE]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        try {
            return $callback();
        } finally {
            DB::purge(self::SEMENTE);
            config(['database.default' => $padrao]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * Uma producao pequena: duas redes, usuarios, clientes, agenda, financeiro e a
     * auditoria que os models gravam sozinhos.
     *
     * @return array<string, mixed>
     */
    private function popularOrigem(): array
    {
        return $this->naOrigem(function (): array {
            $contexto = $this->criarRede('origem');
            $rede = $contexto['rede'];
            $empresa = $contexto['empresa'];
            $admin = $contexto['usuario'];

            // Fora do $fillable de proposito (so a tela de seguranca liga): direto na tabela.
            DB::table('redes')->where('id', $rede->id)->update(['exigir_2fa' => true]);
            // O cast `date` grava no SQLite a hora de quando foi chamado (now()->addDays).
            $empresa->update(['trial_expira_em' => now()->setDate(2027, 1, 3)->setTime(15, 53, 51)]);
            DB::table('usuarios')->where('id', $admin->id)->update(['email_verified_at' => '2026-12-19 10:11:12']);
            $naoAtende = $this->criarUsuarioComum($rede, $empresa);
            $naoAtende->update(['atende' => false]);
            $outraRede = $this->criarRede('outra')['rede'];

            ClienteFactory::new()->count(3)->create(['rede_id' => $rede->id]);
            ClienteFactory::new()->create(['rede_id' => $rede->id, 'nome' => 'Érica']);
            AgendamentoFactory::new()->create(['empresa_id' => $empresa->id, 'rede_id' => $rede->id, 'observacoes' => 'Primeira sessão']);

            $pagamento = PagamentoFactory::new()->create([
                'empresa_id' => $empresa->id, 'rede_id' => $rede->id,
                'valor_total' => 1234.56, 'desconto' => 0.1, 'acrescimo' => 79.9,
                'descricao' => 'Sessão da Érica',
            ]);
            $pagamentoReal = PagamentoFactory::new()->create(['empresa_id' => $empresa->id, 'rede_id' => $rede->id]);
            // Um REAL "torto" gravado direto, como o SQLite guarda uma conta em ponto flutuante.
            DB::table('pagamentos')->where('id', $pagamentoReal->id)->update(['valor_total' => 0.1 + 0.2]);

            // A auditoria que o model gravou sozinho (json em `properties`) ganha um lote (uuid).
            $atividade = Activity::query()->where('subject_type', $pagamento->getMorphClass())->where('subject_id', $pagamento->id)->firstOrFail();
            $lote = (string) Str::uuid();
            DB::table('activity_log')->where('id', $atividade->id)->update(['batch_uuid' => $lote]);

            $horario = DB::table('horarios_atendimento')->insertGetId([
                'rede_id' => $rede->id, 'empresa_id' => $empresa->id, 'dia_semana' => 1,
                // Como o ExpedienteService grava (H:i do formulario).
                'hora_inicio' => '08:30', 'hora_fim' => '18:00', 'ativo' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [
                'rede' => $rede->id,
                'outraRede' => $outraRede->id,
                'empresa' => $empresa->id,
                'admin' => $admin->id,
                'naoAtende' => $naoAtende->id,
                'pagamento' => $pagamento->id,
                'pagamentoReal' => $pagamentoReal->id,
                'atividade' => $atividade->id,
                'propriedades' => DB::table('activity_log')->where('id', $atividade->id)->value('properties'),
                'lote' => $lote,
                'horario' => $horario,
            ];
        });
    }

    private function assertImportou(): void
    {
        $codigo = Artisan::call('banco:importar-sqlite', ['arquivo' => $this->origem]);
        $saida = Artisan::output();

        $this->assertSame(0, $codigo, $saida);
        $this->assertStringContainsString('Importadas', $saida);
    }

    /**
     * @return list<string>
     */
    private function tabelasDaOrigem(): array
    {
        return collect($this->origem()->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))
            ->pluck('name')
            ->reject(fn (string $tabela) => in_array($tabela, [...ImportadorDoSqlite::PULAR_POR_PADRAO, 'migrations'], true))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * As linhas de uma tabela numa forma comparavel entre os dois bancos, pelo tipo da
     * coluna no Postgres: boolean x 0/1; `79.90` x `79.9` num decimal; numa coluna date
     * so a data (o SQLite guarda a hora que o cast escreveu); numa time, `08:30` x
     * `08:30:00`. Nas demais (timestamp, texto, json), o valor inteiro.
     *
     * @return list<string>
     */
    private function linhasNormalizadas(Connection $conexao, string $tabela): array
    {
        $tipos = collect(DB::select('select column_name, data_type from information_schema.columns where table_schema = current_schema() and table_name = ?', [$tabela]))
            ->pluck('data_type', 'column_name')
            ->all();

        $normalizar = static fn (mixed $valor, string $coluna): mixed => match (true) {
            $valor === null => null,
            is_bool($valor) => (int) $valor,
            is_int($valor) || is_float($valor) => round((float) $valor, 6),
            ($tipos[$coluna] ?? null) === 'numeric' => round((float) $valor, 6),
            ($tipos[$coluna] ?? null) === 'date' => substr((string) $valor, 0, 10),
            ($tipos[$coluna] ?? null) === 'time without time zone' => strlen((string) $valor) === 5 ? "{$valor}:00" : $valor,
            default => $valor,
        };

        return $conexao->table($tabela)->get()
            ->map(function (object $linha) use ($normalizar): string {
                $dados = (array) $linha;

                return json_encode(array_map($normalizar, $dados, array_keys($dados)), JSON_THROW_ON_ERROR);
            })
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $tabelas
     * @return array<string, int>
     */
    private function contagens(array $tabelas): array
    {
        return collect($tabelas)->mapWithKeys(fn (string $tabela) => [$tabela => DB::table($tabela)->count()])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function planosDoDestino(): array
    {
        $planos = DB::table('planos')->orderBy('id')->get()->map(fn (object $plano) => (array) $plano)->all();
        $this->assertNotEmpty($planos, 'a migration dos planos grava linhas no destino');

        return $planos;
    }

    /**
     * @param  list<array<string, mixed>>  $planos
     */
    private function assertNadaFoiCopiado(array $planos): void
    {
        $this->assertSame(0, DB::table('redes')->count());
        $this->assertSame(0, DB::table('usuarios')->count());
        $this->assertSame(0, DB::table('clientes')->count());
        $this->assertSame(0, DB::table('activity_log')->count());
        // O esvaziamento das tabelas copiadas voltou junto: os planos da migration ficam.
        $this->assertSame($planos, $this->planosDoDestino());
    }
}
