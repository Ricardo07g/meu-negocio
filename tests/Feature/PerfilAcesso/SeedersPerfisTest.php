<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use App\Modules\Tenant\Models\Rede;
use Database\Seeders\{DesenvolvimentoSeeder, PermissaoSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Os seeders criam perfis pelo model: o Admin e de sistema (rede nula) e os perfis de
 * demonstracao pertencem a rede demo.
 */
class SeedersPerfisTest extends TestCase
{
    use RefreshDatabase;

    private function perfis()
    {
        return PerfilAcesso::withoutGlobalScopes();
    }

    public function test_permissao_seeder_e_idempotente_e_cria_so_o_admin_de_sistema(): void
    {
        $this->seed(PermissaoSeeder::class);
        $this->seed(PermissaoSeeder::class);

        $perfis = $this->perfis()->get();

        $this->assertCount(1, $perfis);
        $this->assertSame(PerfilAcesso::ADMIN, $perfis->first()->name);
        $this->assertNull($perfis->first()->rede_id);
        $this->assertSame(Permissao::count(), $perfis->first()->permissions()->count());
        $this->assertGreaterThan(0, Permissao::count());
    }

    public function test_perfis_demo_nascem_na_rede_demo_e_sao_idempotentes(): void
    {
        $this->seed(PermissaoSeeder::class);
        $rede = Rede::create(['nome' => 'Rede Demo']);
        $seeder = new DesenvolvimentoSeeder;

        $seeder->semearPerfisDemo($rede->id);
        $seeder->semearPerfisDemo($rede->id);

        foreach (['Recepcao', 'Profissional', 'Vendedor', 'Financeiro'] as $nome) {
            $this->assertSame(1, $this->perfis()->where('name', $nome)->count(), $nome);
            $this->assertSame($rede->id, PerfilAcesso::daRede($rede->id, $nome)->rede_id);
            $this->assertGreaterThan(0, PerfilAcesso::daRede($rede->id, $nome)->permissions()->count());
        }

        $this->assertSame(0, $this->perfis()->whereNull('rede_id')->where('name', '!=', PerfilAcesso::ADMIN)->count());
    }

    public function test_perfis_demo_trazem_os_limites_de_desconto_de_exemplo(): void
    {
        $this->seed(PermissaoSeeder::class);
        $rede = Rede::create(['nome' => 'Rede Demo']);

        (new DesenvolvimentoSeeder)->semearPerfisDemo($rede->id);

        $this->assertEquals(5.0, PerfilAcesso::daRede($rede->id, 'Vendedor')->limite_desconto);
        $this->assertEquals(0.0, PerfilAcesso::daRede($rede->id, 'Recepcao')->limite_desconto);

        $gerente = PerfilAcesso::daRede($rede->id, 'Gerente');
        $this->assertEquals(10.0, $gerente->limite_desconto);
        $this->assertTrue($gerente->hasPermissionTo('usuario.editar'));
        $this->assertTrue($gerente->hasPermissionTo('agendamento.criar'));
    }
}
