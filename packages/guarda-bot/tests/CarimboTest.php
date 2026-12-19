<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Ricardo07g\GuardaBot\Carimbo;

class CarimboTest extends TestCase
{
    private function carimbo(): Carimbo
    {
        return app(Carimbo::class);
    }

    public function test_carimbo_gerado_e_lido_na_mesma_sessao(): void
    {
        $emitidoEm = now()->subSeconds(10)->getTimestampMs();
        $valor = $this->carimbo()->gerar($emitidoEm, 'abc');

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([], tokenDaSessao: 'abc'));

        $this->assertNotNull($leitura);
        $this->assertTrue($leitura->daMesmaSessao);
        $this->assertFalse($leitura->vencido);
        $this->assertSame($emitidoEm, $leitura->emitidoEmMs);
    }

    public function test_carimbo_de_outra_sessao_nao_confere(): void
    {
        $valor = $this->carimbo()->gerar(null, 'abc');

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([], tokenDaSessao: 'xyz'));

        $this->assertNotNull($leitura);
        $this->assertFalse($leitura->daMesmaSessao);
    }

    public function test_gerado_com_sessao_e_lido_sem_sessao_nao_confere(): void
    {
        $valor = $this->carimbo()->gerar(null, 'abc');

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([]));

        $this->assertNotNull($leitura);
        $this->assertFalse($leitura->daMesmaSessao);
    }

    public function test_gerado_sem_sessao_e_lido_com_sessao_nao_confere(): void
    {
        $valor = $this->carimbo()->gerar(null, '');

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([], tokenDaSessao: 'abc'));

        $this->assertNotNull($leitura);
        $this->assertFalse($leitura->daMesmaSessao);
    }

    public function test_carimbo_alem_da_validade_esta_vencido(): void
    {
        config(['guarda-bot.armadilha.validade_minutos' => 120]);
        $valor = $this->carimbo()->gerar(now()->subMinutes(121)->getTimestampMs(), 'abc');

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([], tokenDaSessao: 'abc'));

        $this->assertNotNull($leitura);
        $this->assertTrue($leitura->vencido);
    }

    public function test_carimbo_forjado_ou_no_formato_antigo_e_invalido(): void
    {
        $requisicao = $this->requisicao([], tokenDaSessao: 'abc');

        $this->assertNull($this->carimbo()->ler('lixo', $requisicao));
        $this->assertNull($this->carimbo()->ler(app('encrypter')->encryptString('1734600000000'), $requisicao));
    }

    public function test_sem_sessao_o_vinculo_e_vazio_dos_dois_lados(): void
    {
        $valor = $this->carimbo()->gerar();

        $leitura = $this->carimbo()->ler($valor, $this->requisicao([]));

        $this->assertNotNull($leitura);
        $this->assertTrue($leitura->daMesmaSessao);
    }
}
