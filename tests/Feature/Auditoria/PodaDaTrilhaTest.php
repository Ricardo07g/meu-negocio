<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Models\Atividade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Auth, DB};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Poda por retencao: agendada em config/cron.php, le o prazo de config/auditoria.php e, rodando
 * pelo agendador HTTP (sem usuario logado), apaga as linhas velhas de TODAS as redes.
 */
class PodaDaTrilhaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private const AGORA = '2026-08-08 10:30:00';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cron.token' => 'token-de-teste']);
        $this->travelTo(Carbon::parse(self::AGORA));
    }

    private function linha(int $redeId, Carbon $quando): int
    {
        return (int) DB::table('activity_log')->insertGetId([
            'log_name' => 'alteracoes',
            'description' => 'Teste',
            'rede_id' => $redeId,
            'created_at' => $quando,
            'updated_at' => $quando,
        ]);
    }

    public function test_cron_agenda_a_poda_diaria(): void
    {
        $this->assertArrayHasKey('activitylog:clean --force', config('cron.tarefas'));
        $this->assertSame('30 3 * * *', config('cron.tarefas')['activitylog:clean --force']);
    }

    public function test_a_poda_le_a_retencao_do_config_de_auditoria(): void
    {
        $this->assertSame(config('auditoria.retencao_dias'), config('activitylog.delete_records_older_than_days'));
        $this->assertSame(365, config('activitylog.delete_records_older_than_days'));
    }

    public function test_poda_pelo_agendador_http_apaga_linhas_velhas_de_duas_redes_sem_usuario_logado(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        Auth::logout();
        $velhaA = $this->linha($a['rede']->id, now()->subDays(400));
        $velhaB = $this->linha($b['rede']->id, now()->subDays(400));
        $novaA = $this->linha($a['rede']->id, now()->subDays(10));
        $novaB = $this->linha($b['rede']->id, now()->subDays(10));

        $this->postJson(route('cron.executar'), [], ['X-Cron-Token' => 'token-de-teste'])->assertOk();

        $restantes = Atividade::withoutGlobalScopes()->pluck('id')->all();
        $this->assertNotContains($velhaA, $restantes);
        $this->assertNotContains($velhaB, $restantes);
        $this->assertContains($novaA, $restantes);
        $this->assertContains($novaB, $restantes);
    }

    public function test_o_endpoint_do_cron_nao_passa_por_autenticacao_de_usuario(): void
    {
        $middlewares = app('router')->getRoutes()->getByName('cron.executar')->gatherMiddleware();

        $this->assertNotContains('auth', $middlewares);
        $this->assertNotContains('web', $middlewares);
    }
}
