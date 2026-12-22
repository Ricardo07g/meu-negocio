<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Tira do catalogo as permissoes que nenhuma tela ou regra consulta. Elas apareciam como caixas de
 * marcar na tela de Perfis de Acesso e nao liberavam nada — "Estoque › Visualizar" nao abria as
 * Movimentacoes (que usam `movimento_estoque.*`), "Plano › Alterar" nao abria a Assinatura e
 * "Rede › Configurar" nao abria a Seguranca (as duas sao so do Admin, pelo perfil).
 *
 * Os vinculos com perfis e usuarios saem junto (chave estrangeira com cascade da tabela do
 * spatie). Nenhum acesso muda: as permissoes nao tinham efeito. O `PermissaoSeeder` deixou de
 * cria-las, entao o seed do deploy nao as traz de volta.
 */
return new class extends Migration
{
    private const SEM_EFEITO = [
        'rede.ver', 'rede.editar', 'rede.configurar', 'rede.cobranca',
        'estoque.ver', 'estoque.criar', 'estoque.editar', 'estoque.excluir',
        'plano.ver', 'plano.alterar',
        'financeiro.excluir', 'financeiro.relatorio',
        'pagamento.criar', 'pagamento.excluir',
        'empresa.criar', 'empresa.excluir',
    ];

    /** A tabela do Spatie e configuravel (`permission.table_names.permissions`). */
    private static function tabela(): string
    {
        return (string) config('permission.table_names.permissions', 'permissions');
    }

    public function up(): void
    {
        DB::table(self::tabela())
            ->where('guard_name', 'web')
            ->whereIn('name', self::SEM_EFEITO)
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Recria as permissoes (o Admin volta a te-las no proximo seed so se elas voltarem ao
     * catalogo). Os vinculos antigos com perfis nao voltam — nao tinham efeito.
     */
    public function down(): void
    {
        $agora = now();

        foreach (self::SEM_EFEITO as $nome) {
            DB::table(self::tabela())->updateOrInsert(
                ['name' => $nome, 'guard_name' => 'web'],
                ['created_at' => $agora, 'updated_at' => $agora],
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
