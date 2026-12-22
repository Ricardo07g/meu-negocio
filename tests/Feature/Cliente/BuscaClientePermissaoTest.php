<?php

declare(strict_types=1);

namespace Tests\Feature\Cliente;

use App\Modules\Cliente\Models\Cliente;
use Database\Factories\ClienteFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Busca AJAX de clientes (GET clientes/buscar): alimenta o cadastro, a tela de venda e o
 * agendamento rapido da agenda. Abre para `cliente.ver`, `agendamento.criar` ou
 * `agendamento.editar`; a ficha completa (CPF, nascimento, endereco) so vai a quem tem
 * `cliente.ver` — quem so agenda recebe id, nome e telefone.
 */
class BuscaClientePermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    private function criarClienteCompleto(int $redeId): Cliente
    {
        return ClienteFactory::new()->create([
            'rede_id' => $redeId,
            'nome' => 'Maria Aparecida',
            'telefone' => '(11) 99999-8888',
            'email' => 'maria@teste.com',
            'cpf' => '123.456.789-01',
            'data_nascimento' => '1990-05-10',
            'logradouro' => 'Rua das Flores',
            'numero' => '123',
            'cidade' => 'Campinas',
            'estado' => 'SP',
            'cep' => '13000-000',
        ]);
    }

    public function test_quem_ve_clientes_recebe_a_ficha_completa_na_busca(): void
    {
        $contexto = $this->criarRede();
        $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['cliente.ver']);

        $this->getJson(route('clientes.buscar', ['q' => 'Maria']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.nome', 'Maria Aparecida')
            ->assertJsonPath('0.cpf', '123.456.789-01')
            ->assertJsonPath('0.logradouro', 'Rua das Flores')
            ->assertJsonPath('0.email', 'maria@teste.com')
            ->assertJsonPath('0.data_nascimento', '10/05/1990');
    }

    public function test_quem_so_agenda_recebe_apenas_id_nome_e_telefone(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('clientes.buscar', ['q' => 'Maria']))
            ->assertOk()
            ->assertExactJson([[
                'id' => $cliente->id,
                'nome' => 'Maria Aparecida',
                'telefone' => '(11) 99999-8888',
            ]]);
    }

    public function test_payload_reduzido_nao_traz_cpf_nascimento_email_nem_endereco(): void
    {
        $contexto = $this->criarRede();
        $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $response = $this->getJson(route('clientes.buscar', ['q' => 'Maria']))->assertOk();

        foreach (['cpf', 'data_nascimento', 'idade', 'email', 'logradouro', 'numero', 'cidade', 'cep', 'imagem_url'] as $campo) {
            $response->assertJsonMissingPath("0.{$campo}");
        }
        $this->assertStringNotContainsString('123.456.789-01', $response->getContent());
        $this->assertStringNotContainsString('Rua das Flores', $response->getContent());
    }

    public function test_quem_edita_agendamento_tambem_busca_com_payload_reduzido(): void
    {
        $contexto = $this->criarRede();
        $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.editar']);

        $this->getJson(route('clientes.buscar', ['q' => 'Maria']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Maria Aparecida')
            ->assertJsonMissingPath('0.cpf');
    }

    public function test_busca_de_clientes_e_negada_sem_nenhuma_das_permissoes(): void
    {
        $contexto = $this->criarRede();
        $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['servico.ver', 'produto.ver', 'agendamento.ver']);

        $this->getJson(route('clientes.buscar', ['q' => 'Maria']))->assertForbidden();
    }

    public function test_busca_reduzida_nao_alcanca_cliente_de_outra_rede(): void
    {
        $contexto = $this->criarRede();
        $outraRede = $this->criarRede();
        $this->criarClienteCompleto($outraRede['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('clientes.buscar', ['q' => 'Maria']))
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_tela_de_venda_repovoada_nao_expoe_a_ficha_a_quem_nao_ve_clientes(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        // Volta de validacao: o card do cliente escolhido e remontado a partir do old input.
        $this->withSession(['_old_input' => ['cliente_id' => $cliente->id]])
            ->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('Maria Aparecida')
            ->assertDontSee('123.456.789-01')
            ->assertDontSee('Rua das Flores');
    }

    public function test_tela_de_venda_repovoada_mostra_a_ficha_a_quem_ve_clientes(): void
    {
        $contexto = $this->criarRede();
        $cliente = $this->criarClienteCompleto($contexto['rede']->id);
        $this->entrarComPermissoes($contexto, ['agendamento.criar', 'cliente.ver']);

        $this->withSession(['_old_input' => ['cliente_id' => $cliente->id]])
            ->get(route('vendas.create'))
            ->assertOk()
            ->assertSee('123.456.789-01')
            ->assertSee('Rua das Flores');
    }
}
