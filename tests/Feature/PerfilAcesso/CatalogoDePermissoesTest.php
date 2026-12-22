<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Cada caixa de marcar da tela de Perfis de Acesso tem de liberar alguma coisa. Permissao que
 * nenhuma tela ou regra consulta engana quem monta o perfil ("dei Estoque › Visualizar e a pessoa
 * nao ve o estoque").
 */
class CatalogoDePermissoesTest extends TestCase
{
    use RefreshDatabase;

    public function test_toda_permissao_do_catalogo_e_consultada_por_alguma_tela_ou_regra(): void
    {
        $this->garantirSeedsBase();

        $codigo = '';
        $arquivos = Finder::create()->files()
            ->in([app_path(), resource_path('views'), resource_path('js'), base_path('routes')])
            ->exclude(['Migrations'])
            ->name(['*.php', '*.js']);

        foreach ($arquivos as $arquivo) {
            $codigo .= $arquivo->getContents()."\n";
        }

        $semUso = Permissao::pluck('name')
            ->reject(fn (string $nome) => str_contains($codigo, "'{$nome}'") || str_contains($codigo, "\"{$nome}\""))
            ->values()
            ->all();

        $this->assertSame([], $semUso, 'Permissao no catalogo sem nenhuma checagem no codigo: '.implode(', ', $semUso));
    }

    public function test_migration_tira_as_permissoes_sem_efeito_e_mantem_o_perfil(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $antiga = Permissao::create(['name' => 'estoque.ver', 'guard_name' => 'web']);
        $perfil = PerfilAcesso::create(['name' => 'Estoquista', 'guard_name' => 'web', 'rede_id' => $contexto['rede']->id]);
        $perfil->syncPermissions([$antiga, 'movimento_estoque.ver']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require app_path('Modules/PerfilAcesso/Migrations/2026_12_22_100001_remove_permissoes_sem_efeito.php');
        $migration->up();

        $this->assertDatabaseMissing('permissions', ['name' => 'estoque.ver']);
        $this->assertSame(['movimento_estoque.ver'], $perfil->fresh()->permissions->pluck('name')->all());

        // Reversivel: o down recria a permissao (sem o vinculo, que nao tinha efeito).
        $migration->down();
        $this->assertDatabaseHas('permissions', ['name' => 'estoque.ver', 'guard_name' => 'web']);
    }

    public function test_grupos_usam_os_nomes_do_menu_e_a_ordem_das_acoes(): void
    {
        $this->garantirSeedsBase();

        $grupos = app(PerfilAcessoService::class)->permissoesAgrupadas();

        $this->assertSame('Agenda e vendas', $grupos['agendamento']['label']);
        $this->assertSame('Contas a receber', $grupos['pagamento']['label']);
        $this->assertSame('Caixa e recebimentos', $grupos['financeiro']['label']);
        $this->assertSame('agendamento', $grupos->keys()->first(), 'Os grupos seguem a ordem do menu.');
        $this->assertSame(
            ['Visualizar', 'Criar', 'Editar', 'Excluir'],
            $grupos['cliente']['permissoes']->pluck('rotulo')->all(),
        );
    }
}
