<?php

declare(strict_types=1);

namespace Tests\Feature\Cliente;

use App\Enums\StatusVendaProduto;
use App\Modules\Ia\Drivers\FakeIa;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\VendaProduto;
use Database\Factories\ClienteFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Ler a analise guardada (`ia.ver`) e pedir uma nova (`ia.analisar`, a permissao da rota
 * `clientes.carteira.analisar`) sao coisas diferentes: quem so le ve o texto, mas nao o
 * botao "Analisar com IA" nem um convite para clicar nele.
 */
class CarteiraBotaoAnalisarPorPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Rede $rede;

    private Empresa $empresa;

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();
        FakeIa::resetar();

        $contexto = $this->criarRedeAutenticada();
        $this->rede = $contexto['rede'];
        $this->empresa = $contexto['empresa'];
        $this->admin = $contexto['usuario'];
    }

    private function semearCarteira(int $clientes = 6): void
    {
        for ($i = 1; $i <= $clientes; $i++) {
            $cliente = ClienteFactory::new()->create([
                'rede_id' => $this->rede->id,
                'nome' => "Cliente {$i}",
            ]);

            VendaProduto::create([
                'rede_id' => $this->rede->id,
                'empresa_id' => $this->empresa->id,
                'cliente_id' => $cliente->id,
                'usuario_id' => $this->admin->id,
                'data' => now()->subDays(10 * $i)->toDateString(),
                'subtotal' => 100 * $i,
                'desconto' => 0,
                'acrescimo' => 0,
                'valor_total' => 100 * $i,
                'status' => StatusVendaProduto::Ativa->value,
            ]);
        }
    }

    /** O Admin gera a analise que os outros perfis vao ler. */
    private function gerarAnaliseComoAdmin(): void
    {
        FakeIa::$dados = [
            'resumo' => 'Resumo guardado da carteira.',
            'pontos_fortes' => ['Ticket medio saudavel'],
            'alertas' => ['Muitos sumidos'],
            'sugestoes' => ['Reativar clientes'],
        ];
        $this->postJson(route('clientes.carteira.analisar'))->assertOk();
    }

    /** @param list<string> $permissoes */
    private function entrarComPermissoes(array $permissoes): void
    {
        $this->garantirRole('Carteira Teste', $this->rede)->syncPermissions($permissoes);
        $usuario = $this->criarUsuarioComum($this->rede, $this->empresa, 'Carteira Teste');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($usuario);
        session(['empresas_atuais' => [$this->empresa->id]]);
    }

    public function test_quem_so_ve_clientes_nao_alcanca_a_carteira_nem_o_menu(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'ia.ver', 'ia.analisar']);

        // A carteira e quanto cada cliente gasta: sem o financeiro, nem a tela nem a analise.
        $this->get(route('clientes.carteira'))->assertForbidden();
        $this->postJson(route('clientes.carteira.analisar'))
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'motivo' => 'sem_permissao']);
        $this->assertSame(0, FakeIa::$chamadas);

        $this->get(route('clientes.index'))
            ->assertOk()
            ->assertDontSee('Carteira de clientes')
            ->assertDontSee(route('clientes.carteira'), false);
    }

    public function test_com_clientes_e_financeiro_a_carteira_mostra_os_valores_e_o_menu(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('Ticket médio')
            ->assertSee('Carteira de clientes');
    }

    public function test_quem_so_le_a_analise_ve_o_texto_sem_o_botao_de_analisar(): void
    {
        $this->semearCarteira();
        $this->gerarAnaliseComoAdmin();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.ver']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('Leitura da carteira')
            ->assertSee('Resumo guardado da carteira.')
            ->assertDontSee('Analisar com IA')
            ->assertDontSee('btn-analisar-ia')
            ->assertDontSee('clientes/carteira/analisar')
            ->assertDontSee('análises hoje');
    }

    public function test_quem_so_le_e_ainda_nao_ha_analise_ve_aviso_sem_convite_para_clicar(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.ver']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('Ainda não há uma leitura da carteira desta unidade')
            ->assertDontSee('Analisar com IA');
    }

    public function test_quem_so_le_ve_que_a_carteira_mudou_sem_ser_mandado_clicar(): void
    {
        $this->semearCarteira();
        $this->gerarAnaliseComoAdmin();
        // Venda nova muda o hash do pedido: a leitura guardada fica desatualizada.
        $this->semearCarteira(3);
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.ver']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('A carteira mudou desde esta leitura')
            ->assertSee('Ela é atualizada quando uma nova análise for gerada')
            ->assertDontSee('Analisar com IA');
    }

    public function test_quem_pode_analisar_ve_o_botao_e_o_script(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.ver', 'ia.analisar']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('Analisar com IA')
            ->assertSee('btn-analisar-ia')
            ->assertSee('clientes/carteira/analisar')
            ->assertSee('0 de 10 análises hoje');
    }

    public function test_pedir_analise_sem_ia_ver_e_recusado(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.analisar']);

        // A resposta traz o texto da analise: quem nao le analises nao a recebe por aqui.
        $this->postJson(route('clientes.carteira.analisar'))->assertForbidden();
    }

    public function test_sem_ia_ver_nao_aparece_a_leitura_nem_o_botao(): void
    {
        $this->semearCarteira();
        $this->entrarComPermissoes(['cliente.ver', 'pagamento.ver', 'ia.analisar']);

        $this->get(route('clientes.carteira'))
            ->assertOk()
            ->assertSee('Segmentos')
            ->assertDontSee('Leitura da carteira')
            ->assertDontSee('Analisar com IA');
    }
}
