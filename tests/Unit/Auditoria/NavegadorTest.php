<?php

declare(strict_types=1);

namespace Tests\Unit\Auditoria;

use App\Modules\Auditoria\Support\Navegador;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * O dono le "Chrome no Windows", nao o User-Agent inteiro. Os navegadores se fantasiam uns
 * dos outros (o Edge diz que e Chrome, o Chrome diz que e Safari, o iPhone diz que e Mac) —
 * a ordem dos marcadores e o que acerta.
 */
class NavegadorTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string}> */
    public static function agentes(): iterable
    {
        yield 'chrome no windows' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Chrome no Windows',
        ];
        yield 'edge no windows (diz que e chrome)' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
            'Edge no Windows',
        ];
        yield 'safari no iphone (diz que e mac)' => [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
            'Safari no iPhone',
        ];
        yield 'chrome no iphone' => [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0.6778.73 Mobile/15E148 Safari/604.1',
            'Chrome no iPhone',
        ];
        yield 'chrome no android (diz que e linux)' => [
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            'Chrome no Android',
        ];
        yield 'samsung internet no android' => [
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36',
            'Samsung Internet no Android',
        ];
        yield 'firefox no linux' => [
            'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
            'Firefox no Linux',
        ];
        yield 'safari no mac' => [
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
            'Safari no macOS',
        ];
        yield 'opera no mac' => [
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0',
            'Opera no macOS',
        ];
        yield 'chrome no chromebook (diz que e linux)' => [
            'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Chrome no ChromeOS',
        ];
        yield 'sistema conhecido, navegador nao' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AlgumApp/1.0',
            'Outro navegador no Windows',
        ];
        yield 'ferramenta de linha de comando' => ['curl/8.7.1', 'curl/8.7.1'];
    }

    #[DataProvider('agentes')]
    public function test_resume_o_user_agent_em_navegador_e_sistema(string $userAgent, string $esperado): void
    {
        $this->assertSame($esperado, Navegador::resumir($userAgent));
    }

    public function test_sem_user_agent_nao_ha_o_que_mostrar(): void
    {
        $this->assertNull(Navegador::resumir(null));
        $this->assertNull(Navegador::resumir('   '));
    }

    public function test_agente_desconhecido_e_longo_sai_encurtado(): void
    {
        $resumo = Navegador::resumir(str_repeat('x', 300).' y');

        $this->assertNotNull($resumo);
        $this->assertLessThanOrEqual(41, mb_strlen($resumo));
    }
}
