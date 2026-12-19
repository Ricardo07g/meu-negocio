<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Exceptions\NegocioException;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Defesa do Service, sem passar pela policy: o perfil de sistema nao e editado nem
 * excluido, e perfil com usuarios vinculados nao e excluido.
 */
class PerfilAcessoServiceTest extends TestCase
{
    use RefreshDatabase;

    private PerfilAcessoService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(PerfilAcessoService::class);
    }

    public function test_service_nao_atualiza_o_perfil_de_sistema(): void
    {
        $this->criarRede('servico');
        $admin = PerfilAcesso::admin();
        $permissoesAntes = DB::table('role_has_permissions')->where('role_id', $admin->id)->count();

        try {
            $this->service->atualizar($admin, 'Admin Renomeado', ['cliente.ver']);
            $this->fail('O Service deveria recusar a edicao do perfil de sistema.');
        } catch (NegocioException $e) {
            $this->assertSame('O perfil Admin não pode ser editado.', $e->getMessage());
        }

        $this->assertDatabaseHas('roles', ['id' => $admin->id, 'name' => PerfilAcesso::ADMIN, 'rede_id' => null]);
        $this->assertSame($permissoesAntes, DB::table('role_has_permissions')->where('role_id', $admin->id)->count());
    }

    public function test_service_nao_exclui_o_perfil_de_sistema(): void
    {
        $this->criarRede('servico');
        $admin = PerfilAcesso::admin();

        try {
            $this->service->excluir($admin);
            $this->fail('O Service deveria recusar a exclusao do perfil de sistema.');
        } catch (NegocioException $e) {
            $this->assertSame('O perfil Admin não pode ser excluído.', $e->getMessage());
        }

        $this->assertDatabaseHas('roles', ['id' => $admin->id, 'name' => PerfilAcesso::ADMIN]);
    }

    public function test_service_nao_exclui_perfil_com_usuarios_vinculados(): void
    {
        $ctx = $this->criarRede('servico');
        $recepcao = $this->garantirRole('Recepcao', $ctx['rede']);
        $this->criarUsuarioComum($ctx['rede'], $ctx['empresa'], 'Recepcao');

        try {
            $this->service->excluir($recepcao);
            $this->fail('O Service deveria recusar a exclusao de perfil com usuarios vinculados.');
        } catch (NegocioException $e) {
            $this->assertStringContainsString('usuários vinculados', $e->getMessage());
        }

        $this->assertDatabaseHas('roles', ['id' => $recepcao->id]);
    }

    public function test_service_exclui_perfil_de_rede_sem_usuarios(): void
    {
        $ctx = $this->criarRede('servico');
        $vazio = $this->garantirRole('Sem Ninguem', $ctx['rede']);

        $this->service->excluir($vazio);

        $this->assertDatabaseMissing('roles', ['id' => $vazio->id]);
    }
}
