<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Busca;
use PHPUnit\Framework\TestCase;

class BuscaTest extends TestCase
{
    public function test_envolve_o_texto_em_curingas(): void
    {
        $this->assertSame('%ana%', Busca::termo('ana', 'pgsql'));
    }

    public function test_escapa_o_percentual(): void
    {
        $this->assertSame('%50\%%', Busca::termo('50%', 'pgsql'));
    }

    public function test_escapa_o_sublinhado(): void
    {
        $this->assertSame('%a\_b%', Busca::termo('a_b', 'mysql'));
    }

    public function test_escapa_a_barra_invertida(): void
    {
        $this->assertSame('%c:\\\\x%', Busca::termo('c:\\x', 'pgsql'));
    }

    public function test_no_sqlite_o_termo_nao_e_escapado(): void
    {
        $this->assertSame('%50%%', Busca::termo('50%', 'sqlite'));
        $this->assertSame('%a_b%', Busca::termo('a_b', 'sqlite'));
    }
}
