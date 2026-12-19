<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\TipoFormaPagamento;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use Database\Factories\{AgendamentoFactory, CaixaFactory, ClienteFactory, ProdutoFactory, ServicoFactory};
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

        $this->withExceptionHandling();
        $this->post('/_teste/varios')->assertOk();

        $lotes = $this->lotes();
        $this->assertCount(2, array_unique($lotes), 'O request seguinte a excecao abre um lote proprio.');
    }

    public function test_cobrar_um_atendimento_pela_rota_real_grava_tudo_no_mesmo_lote(): void
    {
        $a = $this->criarRedeAutenticada();
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $a['rede']->id, 'empresa_id' => $a['empresa']->id, 'usuario_id' => $a['usuario']->id,
        ]);
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $a['rede']->id, 'valor' => 150.00]);
        $agendamento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $a['rede']->id, 'empresa_id' => $a['empresa']->id, 'cliente_id' => $cliente->id,
            'servico_id' => $servico->id, 'atendente_id' => $a['usuario']->id,
        ]);
        $this->base = (int) Atividade::withoutGlobalScopes()->max('id');

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'agendamento_id' => $agendamento->id,
            'recebimentos' => [[
                'forma_pagamento_id' => FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Dinheiro->value)->firstOrFail()->id,
                'valor' => 150.00,
            ]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        $linhas = Atividade::withoutGlobalScopes()->where('id', '>', $this->base)->get();
        $this->assertGreaterThanOrEqual(3, $linhas->pluck('subject_type')->unique()->count(), 'A cobranca mexe em varios models auditados.');
        $this->assertNotNull($linhas->first()->batch_uuid);
        $this->assertCount(1, $linhas->pluck('batch_uuid')->unique(), 'Toda a operacao compartilha um lote.');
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
