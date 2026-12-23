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
}
