<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Models\Atividade;
use Database\Factories\{ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Uma operacao = um lote: tudo que um request de escrita grava na trilha compartilha o
 * `batch_uuid`; request de leitura nao abre lote; o lote fecha mesmo com erro.
 */
class OperacaoAgrupadaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::post('/_teste/varios', function () {
                $rede = (int) auth()->user()->rede_id;
                ClienteFactory::new()->create(['rede_id' => $rede]);
                ServicoFactory::new()->create(['rede_id' => $rede]);
                ProdutoFactory::new()->create(['rede_id' => $rede]);

                return response('ok');
            });
            Route::get('/_teste/leitura', fn () => response((string) (LogBatch::isOpen() ? 'aberto' : 'fechado')));
            Route::post('/_teste/erro', function () {
                ClienteFactory::new()->create(['rede_id' => (int) auth()->user()->rede_id]);

                throw new \RuntimeException('falha no controller');
            });
            Route::post('/_teste/lote', fn () => response((string) LogBatch::isOpen()));
        });
    }

    private int $base = 0;

    /** Marca o que o preparo do cenario ja gravou (fora de qualquer request). */
    private function cenario(): void
    {
        $this->criarRedeAutenticada();
        $this->base = (int) Atividade::withoutGlobalScopes()->max('id');
    }

    /** @return list<string|null> */
    private function lotes(): array
    {
        return Atividade::withoutGlobalScopes()->where('id', '>', $this->base)
            ->where('log_name', 'alteracoes')->pluck('batch_uuid')->all();
    }

    public function test_um_request_de_escrita_compartilha_o_mesmo_lote(): void
    {
        $this->cenario();

        $this->post('/_teste/varios')->assertOk();

        $lotes = $this->lotes();
        $this->assertGreaterThanOrEqual(3, count($lotes));
        $this->assertNotNull($lotes[0]);
        $this->assertCount(1, array_unique($lotes));
    }

    public function test_dois_requests_geram_lotes_diferentes(): void
    {
        $this->cenario();

        $this->post('/_teste/varios');
        $this->post('/_teste/varios');

        $this->assertCount(2, array_unique($this->lotes()));
    }

    public function test_get_nao_abre_lote(): void
    {
        $this->cenario();

        $this->get('/_teste/leitura')->assertOk()->assertSeeText('fechado');
    }

    public function test_escrita_abre_lote_durante_o_request(): void
    {
        $this->cenario();

        $this->post('/_teste/lote')->assertOk()->assertSeeText('1');
    }

    public function test_lote_fecha_mesmo_quando_o_controller_lanca_excecao(): void
    {
        $this->cenario();
        $this->withoutExceptionHandling();

        try {
            $this->post('/_teste/erro');
            $this->fail('Esperava a excecao do controller.');
        } catch (\RuntimeException) {
            // esperado
        }

        $this->assertFalse(LogBatch::isOpen(), 'O lote nao pode vazar para o request seguinte.');
    }

    public function test_nao_abre_lote_novo_se_ja_ha_um_aberto(): void
    {
        $this->cenario();
        LogBatch::startBatch();
        $uuid = LogBatch::getUuid();

        $this->post('/_teste/varios');

        $this->assertTrue(LogBatch::isOpen());
        $this->assertSame($uuid, LogBatch::getUuid(), 'Lote preexistente nao pode ser substituido nem fechado.');
        LogBatch::endBatch();
    }
}
