<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Busca;
use PHPUnit\Framework\TestCase;

class BuscaTest extends TestCase
{
    public function test_envolve_o_texto_em_curingas(): void
    {
        $this->assertSame('%ana%', Busca::termo('ana'));
    }

    public function test_escapa_o_percentual(): void
    {
        $this->assertSame('%50\%%', Busca::termo('50%'));
    }

    public function test_escapa_o_sublinhado(): void
    {
        $this->assertSame('%a\_b%', Busca::termo('a_b'));
    }

    public function test_escapa_a_barra_invertida(): void
    {
        $this->assertSame('%c:\\\\x%', Busca::termo('c:\\x'));
    }
}
