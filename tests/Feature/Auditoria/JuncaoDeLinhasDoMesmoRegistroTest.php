<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{StatusPagamento, TipoFormaPagamento};
use App\Modules\Auditoria\DTOs\LinhaAuditoria;
use App\Modules\Auditoria\Enums\{DescricaoAtividade, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use Database\Factories\{AgendamentoFactory, CaixaFactory, ClienteFactory, PagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Facades\LogBatch;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Na leitura (tela e PDF), as linhas do mesmo registro dentro da mesma operacao viram uma so.
 * A trilha no banco continua com tudo.
 */
class JuncaoDeLinhasDoMesmoRegistroTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $a;

    private int $base = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->criarRedeAutenticada();
        $this->a['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
    }

    private function marcar(): void
    {
        $this->base = (int) Atividade::withoutGlobalScopes()->max('id');
    }

    private function numaOperacao(callable $acao): void
    {
        LogBatch::startBatch();

        try {
            $acao();
        } finally {
            LogBatch::endBatch();
        }
    }

    /** @return Collection<int, Atividade> */
    private function gravadas(): Collection
    {
        return Atividade::withoutGlobalScopes()->where('rede_id', $this->a['rede']->id)
            ->where('id', '>', $this->base)->orderByDesc('id')->get();
    }

    /** @return Collection<int, LinhaAuditoria> */
    private function narrar(bool $juntar = true): Collection
    {
        return app(Narrador::class)->narrar($this->gravadas(), (int) $this->a['rede']->id, $juntar);
    }

    /** @return list<LinhaAuditoria> a principal e os sub-itens da unica operacao */
    private function linhasDaOperacao(): array
    {
        $operacoes = $this->narrar();
        $this->assertCount(1, $operacoes);

        return [$operacoes->first(), ...$operacoes->first()->subItens];
    }

    public function test_a_cobranca_do_atendimento_junta_as_duas_atualizacoes_da_parcela(): void
    {
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'usuario_id' => $this->a['usuario']->id,
        ]);
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id]);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->a['rede']->id, 'valor' => 150.00]);
        $agendamento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'cliente_id' => $cliente->id,
            'servico_id' => $servico->id, 'atendente_id' => $this->a['usuario']->id,
        ]);
        $this->marcar();

        $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'agendamento_id' => $agendamento->id,
            'recebimentos' => [[
                'forma_pagamento_id' => FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Dinheiro->value)->firstOrFail()->id,
                'valor' => 150.00,
            ]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        $this->assertCount(7, $this->gravadas(), 'A trilha continua com todos os registros.');
        $linhas = $this->linhasDaOperacao();
        $this->assertCount(4, $linhas, 'Titulo, parcela, baixa e agendamento: um por registro.');
        $frases = collect($linhas)->pluck('frase')->implode(' | ');
        $this->assertStringNotContainsString('alterou o valor pago', $frases);
        $this->assertStringNotContainsString('alterou a situação da parcela', $frases);
        $this->assertStringContainsString('criou a parcela 1/1', $frases);
    }

    public function test_abrir_o_caixa_pela_rota_real_nao_gera_mais_um_registro(): void
    {
        $this->marcar();

        $this->post(route('caixas.store'), [
            'saldo_abertura' => 100,
            'data' => now()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');

        $this->assertGreaterThanOrEqual(2, $this->gravadas()->where('log_name', 'alteracoes')->count(), 'Criou e gravou o conta_id.');
        $operacao = $this->narrar()->first();
        $this->assertSame([], $operacao->subItens, 'Sem "+1 registro nesta operacao".');
        $this->assertStringContainsString('caixa', mb_strtolower($operacao->frase));
    }

    public function test_updated_mais_updated_combina_primeiro_antes_e_ultimo_depois(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 10]);
        $this->marcar();

        $this->numaOperacao(function () use ($servico): void {
            $servico->update(['valor' => 20]);
            $servico->update(['valor' => 30, 'nome' => 'Corte Premium']);
        });

        $this->assertCount(2, $this->gravadas());
        $linha = $this->linhasDaOperacao()[0];
        $mudancas = collect($linha->mudancas)->keyBy('campo');
        $this->assertCount(2, $mudancas);
        $preco = $mudancas->first(fn ($m) => str_contains(mb_strtolower($m->campo), 'preço') || str_contains(mb_strtolower($m->campo), 'valor'));
        $this->assertSame('R$ 10,00', $preco->antes);
        $this->assertSame('R$ 30,00', $preco->depois);
    }

    public function test_campo_que_volta_ao_valor_inicial_sai_da_lista(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Corte', 'valor' => 10]);
        $this->marcar();

        $this->numaOperacao(function () use ($servico): void {
            $servico->update(['nome' => 'Outro', 'valor' => 20]);
            $servico->update(['nome' => 'Corte']);
        });

        $linhas = $this->linhasDaOperacao();
        $this->assertCount(1, $linhas);
        $this->assertCount(1, $linhas[0]->mudancas, 'So o preco mudou de fato.');
        $this->assertSame('R$ 20,00', $linhas[0]->mudancas[0]->depois);
    }

    public function test_created_mais_updated_vira_um_created_com_os_valores_finais(): void
    {
        $this->marcar();

        $this->numaOperacao(function (): void {
            $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Massagem', 'valor' => 10]);
            $servico->update(['valor' => 55]);
        });

        $linhas = $this->linhasDaOperacao();
        $this->assertCount(1, $linhas);
        $this->assertStringContainsString('Massagem', $linhas[0]->frase);
        $depois = collect($linhas[0]->mudancas)->pluck('depois')->all();
        $this->assertContains('R$ 55,00', $depois);
        $this->assertNotContains('R$ 10,00', $depois);
    }

    public function test_exclusao_nao_se_junta_com_nada(): void
    {
        $produto = ProdutoFactory::new()->create(['rede_id' => $this->a['rede']->id]);
        $this->marcar();

        $this->numaOperacao(function () use ($produto): void {
            $produto->update(['nome' => 'Novo nome']);
            $produto->delete();
        });

        $this->assertCount(2, $this->linhasDaOperacao());
    }

    public function test_registro_manual_nao_se_junta_com_nada(): void
    {
        $caixa = CaixaFactory::new()->aberto()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'usuario_id' => $this->a['usuario']->id,
        ]);
        $this->marcar();

        $this->numaOperacao(function () use ($caixa): void {
            foreach ([1, 2] as $vez) {
                activity('alteracoes')->performedOn($caixa)->causedBy($this->a['usuario'])
                    ->withProperties(['motivo' => "vez {$vez}"])->log(DescricaoAtividade::CaixaReaberto->value);
            }
        });

        $this->assertCount(2, $this->linhasDaOperacao());
    }

    public function test_os_pontos_de_atencao_da_linha_juntada_sao_a_uniao_das_originais(): void
    {
        $titulo = PagamentoFactory::new()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'valor_total' => 100,
        ]);
        $this->marcar();

        $this->numaOperacao(function () use ($titulo): void {
            $titulo->update(['valor_total' => 90]);
            $titulo->update(['status' => StatusPagamento::Cancelado]);
        });

        $linhas = $this->linhasDaOperacao();
        $this->assertCount(1, $linhas);
        $this->assertEqualsCanonicalizing(
            [TipoPontoDeAtencao::Cancelamento, TipoPontoDeAtencao::AlteracaoDeValor],
            $linhas[0]->tiposDeAtencao,
        );
    }

    public function test_sem_juntar_cada_registro_da_trilha_continua_uma_linha(): void
    {
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'valor' => 10]);
        $this->marcar();

        $this->numaOperacao(function () use ($servico): void {
            $servico->update(['valor' => 20]);
            $servico->update(['valor' => 30]);
        });

        $linha = $this->narrar(juntar: false)->first();
        $this->assertCount(1, $linha->subItens, 'Duas linhas da trilha, duas linhas na leitura 1:1.');
    }
}
