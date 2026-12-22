<?php

declare(strict_types=1);

namespace Tests\Feature\Caixa;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EntraComPermissoes;
use Tests\TestCase;

/**
 * O Caixa Diario e o relatorio de recebimentos sao telas do financeiro: abrem para quem tem
 * `financeiro.ver` (CaixaPolicy::viewAny) e para o Admin, e respondem 403 aos demais perfis.
 */
class PermissoesCaixaTest extends TestCase
{
    use EntraComPermissoes;
    use RefreshDatabase;

    public function test_caixa_diario_abre_para_quem_tem_financeiro_ver(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['financeiro.ver']);

        $this->get(route('caixas.index'))->assertOk();
    }

    public function test_caixa_diario_e_negado_a_perfil_sem_financeiro_ver(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'agendamento.ver', 'agendamento.criar']);

        $this->get(route('caixas.index'))->assertForbidden();
    }

    public function test_recebimentos_abre_para_quem_tem_financeiro_ver(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['financeiro.ver']);

        $this->get(route('caixas.recebimentos'))->assertOk();
    }

    public function test_recebimentos_e_negado_a_perfil_sem_financeiro_ver(): void
    {
        $contexto = $this->criarRede();
        $this->entrarComPermissoes($contexto, ['cliente.ver', 'agendamento.ver', 'agendamento.criar']);

        $this->get(route('caixas.recebimentos'))->assertForbidden();
    }

    public function test_admin_continua_abrindo_caixa_diario_e_recebimentos(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('caixas.index'))->assertOk();
        $this->get(route('caixas.recebimentos'))->assertOk();
    }
}
