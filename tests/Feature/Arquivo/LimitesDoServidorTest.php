<?php

declare(strict_types=1);

namespace Tests\Feature\Arquivo;

use Tests\TestCase;

/**
 * O servidor (FrankenPHP: Caddyfile + php.ini, os mesmos em producao e no local — ADR-0033)
 * precisa aceitar o maior anexo que o app aceita. Se o PHP corta antes, o arquivo some do
 * request sem aviso e a pessoa recebe "falha no envio" em vez da mensagem da validacao.
 * Estes testes leem os arquivos de configuracao do servidor, que a suite nao executa.
 */
class LimitesDoServidorTest extends TestCase
{
    public function test_php_aceita_um_arquivo_maior_que_o_maior_anexo_do_app(): void
    {
        $ini = $this->phpIni();
        $maiorAnexoKb = (int) config('arquivos.max_kb');

        $this->assertGreaterThan(
            $maiorAnexoKb,
            $this->emKb($ini['upload_max_filesize'] ?? '2M'),
            'upload_max_filesize precisa passar do arquivos.max_kb: acima do anexo, quem responde e a validacao do app.'
        );
        $this->assertGreaterThanOrEqual(
            $this->emKb($ini['upload_max_filesize'] ?? '2M'),
            $this->emKb($ini['post_max_size'] ?? '8M'),
            'post_max_size precisa caber o arquivo mais o resto do formulario.'
        );
    }

    public function test_limite_de_corpo_do_servidor_nao_corta_antes_do_php(): void
    {
        $postMaxKb = $this->emKb($this->phpIni()['post_max_size'] ?? '8M');

        $this->assertSame(1, preg_match('/max_size\s+(\d+)MiB/', $this->caddyfile(), $m), 'O Caddyfile precisa limitar o corpo da requisicao.');
        // Estritamente acima: entre o post_max_size e o teto do Caddy, quem responde e o
        // Laravel (413 com a pagina dele), e nao o servidor com uma resposta em branco.
        $this->assertGreaterThan($postMaxKb, (int) $m[1] * 1024);
    }

    public function test_so_o_front_controller_executa_php(): void
    {
        $caddyfile = $this->caddyfile();

        $this->assertStringContainsString('path_regexp (?i)\.(php[0-9]*|phtml|phar)(/|$)', $caddyfile);
        $this->assertStringContainsString('not path /index.php /index.php/*', $caddyfile);
        $this->assertStringContainsString('respond @scripts 404', $caddyfile);
        // Sem o `{path}/index.php` do padrao: pasta nenhuma executa um index.php proprio.
        $this->assertStringContainsString('try_files {path} index.php', $caddyfile);
    }

    /** @return array<string, string> */
    private function phpIni(): array
    {
        $ini = parse_ini_file(base_path('docker/railway/php.ini'), false, INI_SCANNER_RAW);
        $this->assertIsArray($ini);

        return array_map(fn ($valor) => trim((string) $valor, " \"'"), $ini);
    }

    private function caddyfile(): string
    {
        return (string) file_get_contents(base_path('docker/railway/Caddyfile'));
    }

    private function emKb(string $valor): int
    {
        $numero = (int) $valor;

        return match (strtoupper(substr($valor, -1))) {
            'G' => $numero * 1024 * 1024,
            'M' => $numero * 1024,
            'K' => $numero,
            default => intdiv($numero, 1024),
        };
    }
}
