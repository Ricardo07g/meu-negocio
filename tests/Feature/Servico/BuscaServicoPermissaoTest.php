<?php

declare(strict_types=1);

namespace Tests\Feature\Servico;

use App\Modules\Tenant\Models\Rede;
use Database\Factories\ServicoFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * Busca AJAX de servicos (GET servicos/buscar): alimenta o cadastro, a tela de venda e o
 * agendamento rapido da agenda. Abre para `servico.ver`, `agendamento.criar` ou
 * `agendamento.editar`; os demais recebem 403.
 */
class BuscaServicoPermissaoTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    /** @param array{rede: Rede} $contexto */
    private function criarServico(array $contexto): void
    {
        ServicoFactory::new()->avulso()->create([
            'rede_id' => $contexto['rede']->id,
            'nome' => 'Massagem Relaxante',
        ]);
    }

    public function test_quem_ve_servicos_busca_servicos(): void
    {
        $contexto = $this->criarRede();
        $this->criarServico($contexto);
        $this->entrarComPermissoes($contexto, ['servico.ver']);

        $this->getJson(route('servicos.buscar', ['q' => 'Massagem']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Massagem Relaxante');
    }

    public function test_quem_agenda_busca_servicos(): void
    {
        $contexto = $this->criarRede();
        $this->criarServico($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('servicos.buscar', ['q' => 'Massagem']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Massagem Relaxante');
    }

    public function test_quem_edita_agendamento_busca_servicos(): void
    {
        $contexto = $this->criarRede();
        $this->criarServico($contexto);
        $this->entrarComPermissoes($contexto, ['agendamento.editar']);

        $this->getJson(route('servicos.buscar', ['q' => 'Massagem']))
            ->assertOk()
            ->assertJsonPath('0.nome', 'Massagem Relaxante');
    }

    public function test_busca_de_servicos_e_negada_sem_nenhuma_das_permissoes(): void
    {
        $contexto = $this->criarRede();
        $this->criarServico($contexto);
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'produto.ver', 'agendamento.ver']);

        $this->getJson(route('servicos.buscar', ['q' => 'Massagem']))->assertForbidden();
    }

    public function test_busca_de_servicos_nao_alcanca_servico_de_outra_rede(): void
    {
        $contexto = $this->criarRede();
        $this->criarServico($this->criarRede());
        $this->entrarComPermissoes($contexto, ['agendamento.criar']);

        $this->getJson(route('servicos.buscar', ['q' => 'Massagem']))
            ->assertOk()
            ->assertExactJson([]);
    }
}
