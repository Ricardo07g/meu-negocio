<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Enums\{MotivoSemCobranca, TipoFormaPagamento};
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\DTOs\LinhaAuditoria;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Narrador;
use App\Modules\FormaPagamento\Models\FormaPagamento;
use App\Modules\Pagamento\Models\Pagamento;
use Database\Factories\{AgendamentoFactory, CaixaFactory, ClienteFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * "Finalizar e cobrar" grava a cobranca e o fim do atendimento no mesmo lote; a linha do dia
 * precisa dizer que cobrou (e quanto), nao so que finalizou.
 */
class CobrancaDoAtendimentoNarradaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $a;

    private int $base = 0;

    private function cenario(): Agendamento
    {
        $this->a = $this->criarRedeAutenticada();
        $this->a['usuario']->forceFill(['nome' => 'Maria'])->saveQuietly();
        CaixaFactory::new()->aberto()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'usuario_id' => $this->a['usuario']->id,
        ]);
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Ana Exemplo']);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $this->a['rede']->id, 'valor' => 150.00, 'nome' => 'Corte']);
        $agendamento = AgendamentoFactory::new()->confirmado()->create([
            'rede_id' => $this->a['rede']->id, 'empresa_id' => $this->a['empresa']->id, 'cliente_id' => $cliente->id,
            'servico_id' => $servico->id, 'atendente_id' => $this->a['usuario']->id,
        ]);
        $this->base = (int) Atividade::withoutGlobalScopes()->max('id');

        return $agendamento;
    }

    /** @return Collection<int, LinhaAuditoria> */
    private function narrar(): Collection
    {
        $atividades = Atividade::withoutGlobalScopes()->where('rede_id', $this->a['rede']->id)
            ->where('id', '>', $this->base)->orderByDesc('id')->get();

        return app(Narrador::class)->narrar($atividades, (int) $this->a['rede']->id);
    }

    private function cobrar(int $agendamentoId, float $valor = 150.00): void
    {
        $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'agendamento_id' => $agendamentoId,
            'recebimentos' => [[
                'forma_pagamento_id' => FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Dinheiro->value)->firstOrFail()->id,
                'valor' => $valor,
            ]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ])->assertSessionHas('sucesso');
    }

    public function test_cobrar_o_atendimento_vira_a_frase_principal_com_o_valor_da_trilha(): void
    {
        $agendamento = $this->cenario();
        $this->cobrar($agendamento->id);

        $linhas = $this->narrar();

        $this->assertCount(1, $linhas, 'A cobranca inteira e uma operacao.');
        $principal = $linhas->first();
        $this->assertMatchesRegularExpression(
            '/^Maria cobrou o atendimento de Ana Exemplo \(Corte, \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}\) — R\$ 150,00$/u',
            $principal->frase,
        );

        $frases = collect($principal->subItens)->pluck('frase')->implode(' | ');
        $this->assertStringContainsString('finalizou o agendamento', $frases, 'O "finalizou" continua entre os sub-itens.');
        $this->assertGreaterThanOrEqual(5, count($principal->subItens));
    }

    public function test_o_valor_vem_da_trilha_e_nao_do_estado_atual_do_banco(): void
    {
        $agendamento = $this->cenario();
        $this->cobrar($agendamento->id);

        Pagamento::withoutGlobalScopes()->update(['valor_total' => 999.99]);

        $this->assertStringEndsWith('— R$ 150,00', $this->narrar()->first()->frase);
    }

    public function test_finalizar_sem_cobrar_continua_dizendo_que_finalizou(): void
    {
        $agendamento = $this->cenario();

        $this->patch(route('agenda.finalizar', $agendamento), ['motivo_sem_cobranca' => MotivoSemCobranca::Cortesia->value])
            ->assertRedirect();

        $frase = $this->narrar()->first()->frase;
        $this->assertStringContainsString('Maria finalizou o agendamento de Ana Exemplo', $frase);
        $this->assertStringNotContainsString('cobrou', $frase);
    }

    public function test_a_venda_pre_paga_de_servico_sem_agendamento_nao_vira_cobranca_de_atendimento(): void
    {
        $this->cenario();
        $cliente = ClienteFactory::new()->create(['rede_id' => $this->a['rede']->id, 'nome' => 'Bia Exemplo']);
        $servico = ServicoFactory::new()->create(['rede_id' => $this->a['rede']->id, 'valor' => 80.00]);
        $this->base = (int) Atividade::withoutGlobalScopes()->max('id');

        $resposta = $this->post(route('vendas.store'), [
            'tipo_venda' => 'servico',
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->a['usuario']->id,
            'data' => now()->addDay()->format('Y-m-d'),
            'horario' => '10:00',
            'recebimentos' => [[
                'forma_pagamento_id' => FormaPagamento::ativos()->where('tipo', TipoFormaPagamento::Dinheiro->value)->firstOrFail()->id,
                'valor' => 80.00,
            ]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ]);
        $resposta->assertSessionHasNoErrors();

        $this->assertStringNotContainsString('cobrou o atendimento', $this->narrar()->first()->frase);
    }
}
