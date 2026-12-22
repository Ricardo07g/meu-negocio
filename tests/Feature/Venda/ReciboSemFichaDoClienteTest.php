<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Pagamento\Models\Pagamento;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * CPF, e-mail e endereco sao da ficha do cliente (`cliente.ver`). O recibo continua liberado a
 * quem pode ver a venda ou o titulo, mas para quem nao ve clientes sai com nome e telefone —
 * o mesmo recorte da busca de cliente na venda.
 *
 * O PDF e substituido por um duble que guarda a view e os dados; o teste renderiza o HTML
 * com o mesmo usuario logado e confere o que entraria no arquivo.
 */
class ReciboSemFichaDoClienteTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private const CPF = '52998224725';

    private object $captura;

    private function capturarRecibo(): void
    {
        $this->captura = new class
        {
            public ?string $view = null;

            public array $dados = [];
        };

        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('stream')->andReturn(response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']));

        Pdf::shouldReceive('loadView')->once()->andReturnUsing(function ($view, $dados) use ($pdf) {
            $this->captura->view = $view;
            $this->captura->dados = $dados;

            return $pdf;
        });
    }

    private function htmlDoRecibo(): string
    {
        return view($this->captura->view, $this->captura->dados)->render();
    }

    /** @return array{agendamento: Agendamento, pagamento: Pagamento} */
    private function criarVenda(array $contexto): array
    {
        $cliente = ClienteFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'nome' => 'Joana Prado',
            'telefone' => '(11) 98888-7777',
            'cpf' => self::CPF,
            'email' => 'joana.prado@exemplo.test',
            'logradouro' => 'Rua das Acacias',
            'cidade' => 'Campinas',
        ]);
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $contexto['rede']->id, 'valor' => 120.00]);

        $agendamento = AgendamentoFactory::new()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
        ]);
        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'cliente_id' => $cliente->id,
            'agendamento_id' => $agendamento->id,
            'valor_total' => 120.00,
        ]);
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $contexto['rede']->id,
            'empresa_id' => $contexto['empresa']->id,
            'pagamento_id' => $pagamento->id,
            'valor' => 120.00,
        ]);

        return ['agendamento' => $agendamento, 'pagamento' => $pagamento];
    }

    public function test_recibo_da_venda_sem_cliente_ver_mostra_so_nome_e_telefone(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVenda($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.ver']);
        $this->capturarRecibo();

        $this->get(route('vendas.recibo', ['unico', $venda['agendamento']->id]))->assertOk();

        $html = $this->htmlDoRecibo();
        $this->assertStringContainsString('Joana Prado', $html);
        $this->assertStringContainsString('(11) 98888-7777', $html);
        $this->assertStringNotContainsString(self::CPF, $html);
        $this->assertStringNotContainsString('joana.prado@exemplo.test', $html);
        $this->assertStringNotContainsString('Rua das Acacias', $html);
    }

    public function test_recibo_da_venda_com_cliente_ver_traz_a_ficha(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVenda($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.ver', 'cliente.ver']);
        $this->capturarRecibo();

        $this->get(route('vendas.recibo', ['unico', $venda['agendamento']->id]))->assertOk();

        $html = $this->htmlDoRecibo();
        $this->assertStringContainsString(self::CPF, $html);
        $this->assertStringContainsString('joana.prado@exemplo.test', $html);
        $this->assertStringContainsString('Rua das Acacias', $html);
    }

    public function test_comprovante_do_titulo_sem_cliente_ver_nao_traz_cpf_nem_email(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVenda($contexto);
        $this->entrarComPermissoes($contexto, ['pagamento.ver']);
        $this->capturarRecibo();

        $this->get(route('pagamentos.recibo', $venda['pagamento']))->assertOk();

        $html = $this->htmlDoRecibo();
        $this->assertStringContainsString('Joana Prado', $html);
        $this->assertStringNotContainsString(self::CPF, $html);
        $this->assertStringNotContainsString('joana.prado@exemplo.test', $html);
    }

    public function test_comprovante_do_titulo_com_cliente_ver_traz_cpf_e_email(): void
    {
        $contexto = $this->criarRede();
        $venda = $this->criarVenda($contexto);
        $this->entrarComPermissoes($contexto, ['pagamento.ver', 'cliente.ver']);
        $this->capturarRecibo();

        $this->get(route('pagamentos.recibo', $venda['pagamento']))->assertOk();

        $html = $this->htmlDoRecibo();
        $this->assertStringContainsString(self::CPF, $html);
        $this->assertStringContainsString('joana.prado@exemplo.test', $html);
    }
}
