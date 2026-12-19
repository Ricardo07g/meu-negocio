<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Exceptions\AtividadeImutavelException;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Conta\Models\Conta;
use App\Modules\Tenant\Models\Empresa;
use Database\Factories\ClienteFactory;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\{Context, DB, Route};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Trilha de auditoria por rede: cada registro nasce com o tenant de quem/o que foi
 * afetado, so a rede dona le, e nada altera ou apaga um registro (so a poda por retencao).
 */
class AtividadeTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth'])->get('/__auditoria-teste', function () {
            activity()->log('acao do teste');

            return 'ok';
        });
    }

    private function contaDa(Empresa $empresa): Conta
    {
        return Conta::withoutGlobalScopes()->where('empresa_id', $empresa->id)->firstOrFail();
    }

    // --- preenchimento do tenant -------------------------------------------------------

    public function test_rede_e_empresa_vem_do_registro_afetado(): void
    {
        $a = $this->criarRede('a');
        $conta = $this->contaDa($a['empresa']);

        $atividade = activity()->performedOn($conta)->log('alterou a conta');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertSame($a['empresa']->id, $atividade->empresa_id);
    }

    public function test_registro_afetado_vence_o_causer_de_outra_rede(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $atividade = activity()->performedOn($this->contaDa($a['empresa']))->causedBy($b['usuario'])->log('acao');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertSame($a['empresa']->id, $atividade->empresa_id);
    }

    public function test_registro_afetado_so_de_rede_nao_preenche_empresa(): void
    {
        $a = $this->criarRede('a');
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);

        $atividade = activity()->performedOn($cliente)->log('alterou o cliente');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
    }

    public function test_rede_como_registro_afetado(): void
    {
        $a = $this->criarRede('a');

        $atividade = activity()->performedOn($a['rede'])->log('mudou a politica da rede');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
    }

    public function test_empresa_como_registro_afetado(): void
    {
        $a = $this->criarRede('a');
        $extra = $this->criarEmpresaExtra($a['rede']->id, 'Filial');

        $atividade = activity()->performedOn($extra)->log('editou a unidade');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertSame($extra->id, $atividade->empresa_id);
    }

    public function test_sem_registro_afetado_a_rede_vem_do_causer_e_o_nome_e_fotografado(): void
    {
        $a = $this->criarRede('a');
        $nome = $a['usuario']->nome;

        $atividade = activity()->causedBy($a['usuario'])->log('exportou');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
        $this->assertSame($nome, $atividade->causer_nome);

        // Snapshot: renomear o usuario depois nao reescreve a historia.
        $a['usuario']->update(['nome' => 'Outro Nome']);
        $this->assertSame($nome, Atividade::withoutGlobalScopes()->findOrFail($atividade->id)->causer_nome);
    }

    public function test_sem_registro_nem_causer_a_rede_vem_do_usuario_logado(): void
    {
        $a = $this->criarRede('a');
        $this->actingAs($a['usuario']);

        $atividade = activity()->causedByAnonymous()->log('acao anonima');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->causer_id);
        // Causer anonimo nao herda o nome de quem esta logado.
        $this->assertNull($atividade->causer_nome);
    }

    /**
     * Registro de nivel de rede (sem `empresa_id`: catalogo, rede, perfil, usuario) nao e de
     * nenhuma unidade: a do Context (a tela aberta) nao entra, como no Usuario.
     */
    public function test_registro_afetado_de_nivel_de_rede_nao_herda_a_unidade_do_contexto(): void
    {
        $a = $this->criarRede('a');
        Context::add('rede_id', $a['rede']->id);
        Context::add('empresa_id', $a['empresa']->id);

        foreach ([
            'cliente' => ClienteFactory::new()->create(['rede_id' => $a['rede']->id]),
            'rede' => $a['rede'],
            'perfil' => $this->garantirRole('Recepcao', $a['rede']),
        ] as $tipo => $sujeito) {
            $atividade = activity()->performedOn($sujeito)->causedBy($a['usuario'])->log("alterou {$tipo}");

            $this->assertSame($a['rede']->id, $atividade->rede_id, $tipo);
            $this->assertNull($atividade->empresa_id, "{$tipo} nao e de uma unidade");
        }

        // Sem registro afetado, a unidade do Context continua valendo.
        $this->assertSame($a['empresa']->id, activity()->causedBy($a['usuario'])->log('sem registro')->empresa_id);
    }

    public function test_sem_registro_causer_nem_login_a_rede_vem_do_contexto(): void
    {
        $a = $this->criarRede('a');
        Context::add('rede_id', $a['rede']->id);
        Context::add('empresa_id', $a['empresa']->id);

        $atividade = activity()->log('job sem usuario');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertSame($a['empresa']->id, $atividade->empresa_id);
    }

    public function test_empresa_do_contexto_de_outra_rede_nao_entra(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        Context::add('rede_id', $a['rede']->id);
        Context::add('empresa_id', $a['empresa']->id);

        $atividade = activity()->causedBy($b['usuario'])->log('acao');

        $this->assertSame($b['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
    }

    public function test_sem_nenhuma_fonte_fica_sem_rede(): void
    {
        $this->garantirSeedsBase();

        $atividade = activity()->log('sem tenant');

        $this->assertNull($atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
    }

    // --- leitura por rede ---------------------------------------------------------------

    public function test_admin_da_rede_a_nao_le_atividade_da_rede_b(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $daA = activity()->performedOn($a['rede'])->log('da rede a');
        $daB = activity()->performedOn($b['rede'])->log('da rede b');
        $semRede = activity()->log('sem rede');

        // Sem login (console, fila, poda) o escopo nao filtra.
        $ids = [$daA->id, $daB->id, $semRede->id];
        $this->assertEqualsCanonicalizing($ids, Atividade::whereIn('id', $ids)->pluck('id')->all());

        $this->actingAs($a['usuario']);

        $this->assertSame([$daA->id], Atividade::whereIn('id', $ids)->pluck('id')->all());
        $this->assertNull(Atividade::find($daB->id));
        $this->assertNull(Atividade::find($semRede->id));
        $this->assertFalse(Atividade::whereIn('id', $ids)->where('rede_id', '!=', $a['rede']->id)->exists());
    }

    // --- imutabilidade -----------------------------------------------------------------

    public function test_alterar_atividade_e_recusado(): void
    {
        $a = $this->criarRede('a');
        $atividade = activity()->performedOn($a['rede'])->log('original');

        try {
            $atividade->update(['description' => 'adulterada']);
            $this->fail('A trilha de auditoria aceitou uma alteracao.');
        } catch (AtividadeImutavelException) {
            // esperado
        }

        $this->assertSame('original', DB::table('activity_log')->where('id', $atividade->id)->value('description'));
    }

    public function test_excluir_atividade_e_recusado(): void
    {
        $a = $this->criarRede('a');
        $atividade = activity()->performedOn($a['rede'])->log('original');

        try {
            $atividade->delete();
            $this->fail('A trilha de auditoria aceitou uma exclusao.');
        } catch (AtividadeImutavelException) {
            // esperado
        }

        $this->assertTrue(DB::table('activity_log')->where('id', $atividade->id)->exists());
    }

    /** Os atalhos sem eventos tambem nao passam: o append-only nao depende do `updating`/`deleting`. */
    public function test_alterar_ou_excluir_sem_eventos_tambem_e_recusado(): void
    {
        $a = $this->criarRede('a');
        $atividade = activity()->performedOn($a['rede'])->log('original');

        foreach ([
            fn () => $atividade->fill(['description' => 'adulterada'])->saveQuietly(),
            fn () => $atividade->deleteQuietly(),
        ] as $tentativa) {
            try {
                $tentativa();
                $this->fail('A trilha de auditoria aceitou uma escrita sem eventos.');
            } catch (AtividadeImutavelException) {
                // esperado
            }
        }

        $this->assertSame('original', DB::table('activity_log')->where('id', $atividade->id)->value('description'));
    }

    /**
     * Escrita em massa nao passa pelo model: o builder recusa cada atalho que vira um UPDATE
     * (ou um INSERT por cima de uma linha existente).
     *
     * @return array<string, array{\Closure(int): mixed}>
     */
    public static function escritasEmMassa(): array
    {
        return [
            'update' => [fn (int $id) => Atividade::query()->where('id', $id)->update(['description' => 'adulterada'])],
            'increment' => [fn (int $id) => Atividade::query()->where('id', $id)->increment('subject_id')],
            'decrement' => [fn (int $id) => Atividade::query()->where('id', $id)->decrement('subject_id')],
            'upsert' => [fn (int $id) => Atividade::query()->upsert([['id' => $id, 'log_name' => 'x', 'description' => 'adulterada']], ['id'], ['description'])],
            'touch' => [fn (int $id) => Atividade::query()->where('id', $id)->touch()],
            'touch de coluna' => [fn (int $id) => Atividade::query()->where('id', $id)->touch('created_at')],
            'incrementEach' => [fn (int $id) => Atividade::query()->where('id', $id)->incrementEach(['subject_id' => 1])],
            'decrementEach' => [fn (int $id) => Atividade::query()->where('id', $id)->decrementEach(['subject_id' => 1])],
            'updateOrInsert' => [fn (int $id) => Atividade::query()->updateOrInsert(['id' => $id], ['description' => 'adulterada'])],
            'updateFrom' => [fn (int $id) => Atividade::query()->where('id', $id)->updateFrom(['description' => 'adulterada'])],
        ];
    }

    #[DataProvider('escritasEmMassa')]
    public function test_escrita_em_massa_e_recusada(\Closure $tentativa): void
    {
        $a = $this->criarRede('a');
        $atividade = activity()->performedOn($a['rede'])->log('original');
        $antes = DB::table('activity_log')->where('id', $atividade->id)->first();

        try {
            $tentativa($atividade->id);
            $this->fail('A trilha de auditoria aceitou uma escrita em massa.');
        } catch (AtividadeImutavelException) {
            // esperado
        }

        $this->assertEquals($antes, DB::table('activity_log')->where('id', $atividade->id)->first());
    }

    /** A poda por retencao apaga em massa: o delete em massa continua liberado. */
    public function test_delete_em_massa_continua_liberado(): void
    {
        $a = $this->criarRede('a');
        $atividade = activity()->performedOn($a['rede'])->log('original');

        Atividade::query()->where('id', $atividade->id)->delete();

        $this->assertFalse(DB::table('activity_log')->where('id', $atividade->id)->exists());
    }

    // --- escopo: recusa -------------------------------------------------------------------

    public function test_logado_sem_rede_nao_le_nenhuma_atividade(): void
    {
        $a = $this->criarRede('a');
        activity()->performedOn($a['rede'])->log('da rede a');

        $semRede = $a['usuario']->replicate();
        $semRede->rede_id = null;
        $this->actingAs($semRede);

        $this->assertSame(0, Atividade::count());
    }

    public function test_autenticavel_que_nao_e_usuario_nao_le_nenhuma_atividade(): void
    {
        $a = $this->criarRede('a');
        activity()->performedOn($a['rede'])->log('da rede a');

        $this->actingAs(new User);

        $this->assertSame(0, Atividade::count());
    }

    public function test_empresa_explicita_de_outra_rede_e_descartada(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $atividade = new Atividade;
        $atividade->forceFill([
            'log_name' => 'default',
            'description' => 'x',
            'rede_id' => $a['rede']->id,
            'empresa_id' => $b['empresa']->id,
        ])->save();

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);

        $propria = new Atividade;
        $propria->forceFill([
            'log_name' => 'default',
            'description' => 'y',
            'rede_id' => $a['rede']->id,
            'empresa_id' => $a['empresa']->id,
        ])->save();

        $this->assertSame($a['empresa']->id, $propria->empresa_id);
    }

    /** Tenant e origem sao do `creating`: atribuicao em massa nao os escolhe. */
    public function test_tenant_e_origem_nao_entram_por_atribuicao_em_massa(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $atividade = new Atividade([
            'log_name' => 'default',
            'description' => 'em massa',
            'id' => 987_654,
            'rede_id' => $b['rede']->id,
            'empresa_id' => $b['empresa']->id,
            'ip' => '198.51.100.20',
            'navegador' => 'Navegador forjado',
            'causer_nome' => 'Nome forjado',
        ]);
        $atividade->subject()->associate($a['rede']);
        $atividade->save();

        $this->assertNotSame(987_654, $atividade->id);
        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
        $this->assertNull($atividade->ip);
        $this->assertNull($atividade->navegador);
        $this->assertNull($atividade->causer_nome);
        $this->assertSame('em massa', $atividade->description);
    }

    // --- retencao -----------------------------------------------------------------------

    public function test_poda_apaga_o_que_passou_da_retencao_e_mantem_o_resto(): void
    {
        $a = $this->criarRede('a');
        $velha = activity()->performedOn($a['rede'])->createdAt(now()->subDays(400))->log('velha');
        $quaseVencida = activity()->performedOn($a['rede'])->createdAt(now()->subDays(364))->log('quase');
        $nova = activity()->performedOn($a['rede'])->log('nova');

        $this->artisan('activitylog:clean', ['--force' => true])->assertSuccessful();

        $restantes = DB::table('activity_log')->pluck('id')->all();
        $this->assertNotContains($velha->id, $restantes);
        $this->assertContains($quaseVencida->id, $restantes);
        $this->assertContains($nova->id, $restantes);
    }

    public function test_configuracao_aponta_o_model_e_a_retencao_padrao(): void
    {
        $this->assertSame(Atividade::class, config('activitylog.activity_model'));
        $this->assertSame(365, config('activitylog.delete_records_older_than_days'));
        $this->assertSame(365, config('auditoria.retencao_dias'));
        $this->assertSame('America/Sao_Paulo', config('auditoria.fuso'));
        $this->assertSame(31, config('auditoria.exportacao_max_dias'));
        $this->assertSame(20000, config('auditoria.exportacao_max_linhas'));
        $this->assertSame(2000, config('auditoria.pdf_max_linhas'));
    }

    /** @return array{auditoria: int, activitylog: int} */
    private function retencaoCom(?string $valor): array
    {
        $repo = Env::getRepository();
        $valor === null ? $repo->clear('AUDITORIA_RETENCAO_DIAS') : $repo->set('AUDITORIA_RETENCAO_DIAS', $valor);

        try {
            return [
                'auditoria' => (require config_path('auditoria.php'))['retencao_dias'],
                'activitylog' => (require config_path('activitylog.php'))['delete_records_older_than_days'],
            ];
        } finally {
            $repo->clear('AUDITORIA_RETENCAO_DIAS');
        }
    }

    public function test_retencao_segue_a_variavel_nos_dois_configs(): void
    {
        $this->assertSame(['auditoria' => 90, 'activitylog' => 90], $this->retencaoCom('90'));
    }

    /** Um valor vazio ou invalido nao pode virar "0 dias" e podar a trilha inteira. */
    public function test_retencao_vazia_ou_invalida_cai_no_padrao(): void
    {
        foreach (['', '0', '-5', 'abc'] as $valor) {
            $this->assertSame(['auditoria' => 365, 'activitylog' => 365], $this->retencaoCom($valor), "valor '{$valor}'");
        }
    }

    // --- origem da acao -----------------------------------------------------------------

    public function test_request_real_grava_ip_navegador_request_id_e_nome(): void
    {
        ['usuario' => $usuario, 'rede' => $rede] = $this->criarRedeAutenticada();
        $navegador = 'Mozilla/5.0 (X11; Linux x86_64) '.str_repeat('a', 300);

        $resposta = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('User-Agent', $navegador)
            ->get('/__auditoria-teste')
            ->assertOk();

        $atividade = Atividade::where('description', 'acao do teste')->sole();
        $this->assertSame($rede->id, $atividade->rede_id);
        $this->assertSame('203.0.113.7', $atividade->ip);
        $this->assertSame(mb_substr($navegador, 0, 255), $atividade->navegador);
        $this->assertSame($resposta->headers->get('X-Request-Id'), $atividade->properties['request_id'] ?? null);
        $this->assertSame($usuario->nome, $atividade->causer_nome);
    }

    public function test_console_grava_ip_e_navegador_nulos(): void
    {
        $a = $this->criarRede('a');

        $atividade = activity()->performedOn($a['rede'])->causedBy($a['usuario'])->log('pelo console');

        $this->assertNull($atividade->ip);
        $this->assertNull($atividade->navegador);
        $this->assertArrayNotHasKey('request_id', $atividade->properties->all());
        $this->assertSame($a['usuario']->nome, $atividade->causer_nome);
    }

    public function test_atividade_de_usuario_e_da_rede_e_nao_herda_a_empresa_de_preferencia(): void
    {
        $a = $this->criarRede('a');
        Context::add('rede_id', $a['rede']->id);
        Context::add('empresa_id', $a['empresa']->id);

        $atividade = activity('acessos')->performedOn($a['usuario'])->log('Entrou');

        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->empresa_id);
    }

    public function test_atividade_de_usuario_aceita_empresa_explicita_da_mesma_rede(): void
    {
        $a = $this->criarRede('a');

        $atividade = activity('acessos')->performedOn($a['usuario'])->tap(
            fn (Atividade $registro) => $registro->empresa_id = $a['empresa']->id
        )->log('Entrou');

        $this->assertSame($a['empresa']->id, $atividade->empresa_id);
    }

    /**
     * Linha de uma rede com quem fez de outra: o nome, o IP e o navegador sao dessa outra
     * pessoa e nao ficam na trilha da primeira — a linha mostra so "Usuario #id".
     */
    public function test_causer_de_outra_rede_nao_deixa_nome_ip_nem_navegador(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $conta = $this->contaDa($a['empresa']);
        Route::middleware(['web', 'auth'])->get('/__auditoria-outra-rede', function () use ($conta) {
            activity()->performedOn($conta)->causedBy(auth()->user())->log('acao de outra rede');

            return 'ok';
        });

        $this->actingAs($b['usuario'])
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64)')
            ->get('/__auditoria-outra-rede')
            ->assertOk();

        $atividade = Atividade::withoutGlobalScopes()->where('description', 'acao de outra rede')->sole();
        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertSame($b['usuario']->id, $atividade->causer_id);
        $this->assertNull($atividade->causer_nome);
        $this->assertNull($atividade->ip);
        $this->assertNull($atividade->navegador);
    }

    /** A tentativa anonima na conta de alguem continua com a origem (o IP de quem tentou). */
    public function test_tentativa_anonima_mantem_ip_e_navegador(): void
    {
        $a = $this->criarRede('a');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64)')
            ->post('/login', ['email' => $a['usuario']->email, 'password' => 'senha-errada-1234']);

        $atividade = Atividade::withoutGlobalScopes()->where('log_name', 'acessos')->sole();
        $this->assertNull($atividade->causer_id);
        $this->assertSame('203.0.113.9', $atividade->ip);
        $this->assertSame('Mozilla/5.0 (X11; Linux x86_64)', $atividade->navegador);
    }

    /**
     * O agendador HTTP (POST /cron/executar) roda comandos dentro da requisicao do Cron
     * Trigger: o que eles gravam nao tem a origem do Worker.
     */
    public function test_tarefa_do_agendador_http_nao_grava_a_origem_do_worker(): void
    {
        $a = $this->criarRede('a');
        $this->app->make(ConsoleKernel::class)->registerCommand(
            new ClosureCommand('auditoria:tarefa-de-teste', fn () => activity()->performedOn($a['rede'])->log('pela tarefa agendada')),
        );
        config(['cron.token' => 'token-de-teste', 'cron.tarefas' => ['auditoria:tarefa-de-teste' => '* * * * *']]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.30'])
            ->withHeader('User-Agent', 'Cloudflare-Workers')
            ->postJson(route('cron.executar'), [], ['X-Cron-Token' => 'token-de-teste'])
            ->assertOk();

        $atividade = Atividade::withoutGlobalScopes()->where('description', 'pela tarefa agendada')->sole();
        $this->assertSame($a['rede']->id, $atividade->rede_id);
        $this->assertNull($atividade->ip);
        $this->assertNull($atividade->navegador);
    }
}
