<?php

declare(strict_types=1);

namespace Tests\Feature\PerfilAcesso;

use PHPUnit\Framework\TestCase;

/**
 * Perfis e permissoes passam pelos models do modulo, nunca pelos do Spatie — em app/,
 * database/ (seeders, factories, migrations) e routes/.
 *
 * - `Role` base nao tem o escopo de rede: listaria, acharia e atribuiria perfis de
 *   qualquer rede.
 * - `Permission` base: seus estaticos (`findByName`, `create`...) reapontam o
 *   PermissionRegistrar para a classe base, e o cache unico voltaria a carregar os
 *   perfis pelo escopo de quem o aquecesse.
 */
class ArquiteturaPerfisTest extends TestCase
{
    private const PASTAS_VARRIDAS = ['app', 'database', 'routes'];

    private const CLASSES_PROIBIDAS = [
        'Role' => 'app/Modules/PerfilAcesso/Models/PerfilAcesso.php',
        'Permission' => 'app/Modules/PerfilAcesso/Models/Permissao.php',
    ];

    public function test_o_detector_pega_import_simples_agrupado_e_fqcn(): void
    {
        $padrao = self::padrao('Role');

        $this->assertMatchesRegularExpression($padrao, 'use Spatie\Permission\Models\Role;');
        $this->assertMatchesRegularExpression($padrao, 'use Spatie\Permission\Models\{Permission, Role};');
        $this->assertMatchesRegularExpression($padrao, '\Spatie\Permission\Models\Role::class');
        $this->assertDoesNotMatchRegularExpression($padrao, 'use Spatie\Permission\Models\Permission;');
        $this->assertDoesNotMatchRegularExpression($padrao, 'use Spatie\Permission\Contracts\Role;');
    }

    /** Seeders, factories, migrations e rotas tambem resolvem perfis: entram na varredura. */
    public function test_varredura_cobre_app_database_e_routes(): void
    {
        $varridos = self::arquivosVarridos();

        $this->assertContains('app/Modules/PerfilAcesso/Models/PerfilAcesso.php', $varridos);
        $this->assertContains('database/seeders/PermissaoSeeder.php', $varridos);
        $this->assertContains('database/factories/UsuarioFactory.php', $varridos);
        $this->assertContains('routes/web.php', $varridos);
    }

    public function test_codigo_nao_referencia_o_role_do_spatie_fora_do_perfil_acesso(): void
    {
        $this->assertSame([], $this->arquivosQueReferenciam('Role'));
    }

    public function test_codigo_nao_referencia_o_permission_do_spatie_fora_da_permissao(): void
    {
        $this->assertSame([], $this->arquivosQueReferenciam('Permission'));
    }

    /** @return list<string> caminhos relativos a raiz do projeto */
    private function arquivosQueReferenciam(string $classe): array
    {
        $raiz = dirname(__DIR__, 3);
        $permitido = self::CLASSES_PROIBIDAS[$classe];

        return array_values(array_filter(
            self::arquivosVarridos(),
            fn (string $relativo) => $relativo !== $permitido
                && preg_match(self::padrao($classe), (string) file_get_contents($raiz.'/'.$relativo)) === 1,
        ));
    }

    /** @return list<string> todo .php das pastas varridas, relativo a raiz do projeto */
    private static function arquivosVarridos(): array
    {
        $raiz = dirname(__DIR__, 3);
        $encontrados = [];

        foreach (self::PASTAS_VARRIDAS as $pasta) {
            $arquivos = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($raiz.'/'.$pasta, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($arquivos as $arquivo) {
                if (str_ends_with($arquivo->getFilename(), '.php')) {
                    $encontrados[] = str_replace($raiz.'/', '', $arquivo->getPathname());
                }
            }
        }

        sort($encontrados);

        return $encontrados;
    }

    /** `Spatie\Permission\Models\X` direto ou dentro de um `use ...\Models\{A, X}`. */
    private static function padrao(string $classe): string
    {
        return '/Spatie\\\\Permission\\\\Models\\\\(?:'.$classe.'\b|\{[^}]*\b'.$classe.'\b[^}]*\})/';
    }
}
