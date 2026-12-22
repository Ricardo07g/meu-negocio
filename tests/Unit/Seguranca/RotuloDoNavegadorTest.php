<?php

declare(strict_types=1);

namespace Tests\Unit\Seguranca;

use App\Modules\Seguranca\Support\RotuloDoNavegador;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** O rotulo que o Admin le no pedido ("Chrome no Windows"): o User-Agent cru nunca e guardado. */
class RotuloDoNavegadorTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: string}> */
    public static function agentes(): array
    {
        return [
            'chrome no windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome no Windows'],
            'edge no windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'Edge no Windows'],
            'safari no mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari no macOS'],
            'safari no iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Safari no iPhone'],
            'chrome no android' => ['Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome no Android'],
            'firefox no linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox no Linux'],
            'chrome no ipad' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome no iPad'],
            'opera no windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0', 'Opera no Windows'],
            'vazio' => ['', 'Navegador desconhecido'],
            'nulo' => [null, 'Navegador desconhecido'],
            'robo' => ['curl/8.7.1', 'Navegador desconhecido'],
        ];
    }

    #[DataProvider('agentes')]
    public function test_rotulo_do_navegador(?string $userAgent, string $esperado): void
    {
        $this->assertSame($esperado, RotuloDoNavegador::de($userAgent));
    }

    public function test_rotulo_cabe_na_coluna(): void
    {
        $this->assertLessThanOrEqual(60, mb_strlen(RotuloDoNavegador::de(str_repeat('x', 500))));
    }
}
