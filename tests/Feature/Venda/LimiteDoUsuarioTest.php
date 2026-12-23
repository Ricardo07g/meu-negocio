<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Limite de desconto de quem vende (spec 2026-12-22, secao 9): mora no perfil, nasce em 0% e o
 * Admin do sistema nao tem limite.
 */
class LimiteDoUsuarioTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    public function test_admin_nao_tem_limite(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->assertNull($contexto['usuario']->limiteDeDesconto());
    }

    public function test_perfil_novo_nasce_com_zero(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $vendedor = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Vendedor');

        $this->assertTrue(Schema::hasColumn('roles', 'limite_desconto'));
        $this->assertSame(0.0, $vendedor->limiteDeDesconto());
        $this->assertFalse(PerfilAcesso::daRede($contexto['rede']->id, 'Vendedor')->temPoderSobreDesconto());
    }

    public function test_limite_vem_do_perfil(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $vendedor = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Vendedor');
        $perfil = PerfilAcesso::daRede($contexto['rede']->id, 'Vendedor');
        $perfil->forceFill(['limite_desconto' => 7.5])->save();

        $this->assertSame(7.5, $vendedor->fresh()->limiteDeDesconto());
        $this->assertTrue($perfil->fresh()->temPoderSobreDesconto());
    }

    public function test_maior_limite_entre_perfis(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $vendedor = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Vendedor');
        PerfilAcesso::daRede($contexto['rede']->id, 'Vendedor')->forceFill(['limite_desconto' => 5])->save();
        $gerente = $this->garantirRole('Gerente', $contexto['rede']);
        $gerente->forceFill(['limite_desconto' => 12])->save();
        $vendedor->assignRole($gerente);

        $this->assertSame(12.0, $vendedor->fresh()->limiteDeDesconto());
    }

    // ── Teto de quem aprova (etapa 2): o limite so dos perfis com `desconto.aprovar` ──

    private function perfil(string $nome, float $limite, array $permissoes, mixed $rede): PerfilAcesso
    {
        $perfil = $this->garantirRole($nome, $rede);
        $perfil->forceFill(['limite_desconto' => $limite])->save();
        $perfil->syncPermissions($permissoes);

        return $perfil;
    }

    public function test_admin_aprova_sem_teto(): void
    {
        $contexto = $this->criarRedeAutenticada();

        $this->assertNull($contexto['usuario']->tetoDeAprovacaoDeDesconto());
    }

    public function test_teto_e_o_limite_do_perfil_que_aprova(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->perfil('Gerente', 10, ['desconto.aprovar'], $contexto['rede']);
        $gerente = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');

        $this->assertSame(10.0, $gerente->tetoDeAprovacaoDeDesconto());
    }

    public function test_sem_a_permissao_o_teto_e_zero(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->perfil('Vendedor', 10, ['agendamento.criar'], $contexto['rede']);
        $vendedor = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Vendedor');

        $this->assertSame(0.0, $vendedor->tetoDeAprovacaoDeDesconto());
        $this->assertSame(10.0, $vendedor->limiteDeDesconto());
    }

    public function test_limite_de_perfil_que_nao_aprova_nao_aumenta_o_teto(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $vendas = $this->perfil('Vendas', 20, ['agendamento.criar'], $contexto['rede']);
        $this->perfil('Gerente', 10, ['desconto.aprovar'], $contexto['rede']);
        $pessoa = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Gerente');
        $pessoa->assignRole($vendas);

        $this->assertSame(10.0, $pessoa->fresh()->tetoDeAprovacaoDeDesconto());
        $this->assertSame(20.0, $pessoa->fresh()->limiteDeDesconto());
    }
}
