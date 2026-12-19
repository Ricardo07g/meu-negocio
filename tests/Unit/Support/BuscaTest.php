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

    public function test_parece_id_so_com_digitos_que_cabem_num_bigint(): void
    {
        $this->assertTrue(Busca::pareceId('42'));
        $this->assertTrue(Busca::pareceId(str_repeat('9', 18)));
        foreach (['ana', '', '4 2', '-1', str_repeat('9', 19)] as $nao) {
            $this->assertFalse(Busca::pareceId($nao), "valor: '{$nao}'");
        }
    }
}
