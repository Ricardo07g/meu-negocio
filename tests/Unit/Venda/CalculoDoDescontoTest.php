<?php

declare(strict_types=1);

namespace Tests\Unit\Venda;

use App\Exceptions\NegocioException;
use App\Modules\Servico\Models\Servico;
use App\Support\Venda\CalculoDoDesconto;
use Tests\TestCase;

/**
 * A conta do desconto (spec 2026-12-22, secao 7): sempre pelos totais, em centavos, e o
 * desconto da venda e liquido — acrescimo numa linha compensa desconto noutra.
 */
class CalculoDoDescontoTest extends TestCase
{
    public function test_desconto_liquido_compensa_acrescimo(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([
            ['tabela' => 10000, 'cobrado' => 9000],
            ['tabela' => 5000, 'cobrado' => 6000],
        ]);

        $this->assertSame(150.0, $calculo->tabela());
        $this->assertSame(150.0, $calculo->cobrado());
        $this->assertSame(0.0, $calculo->desconto());
        $this->assertSame(10.0, $calculo->descontoBruto());
        $this->assertSame(10.0, $calculo->acrescimoBruto());
        $this->assertSame(0.0, $calculo->percentual());
    }

    public function test_percentual_com_duas_casas(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 23000, 'cobrado' => 21000]]);

        $this->assertSame(20.0, $calculo->desconto());
        $this->assertSame(8.70, $calculo->percentual());
    }

    public function test_excede_e_estrito(): void
    {
        $noLimite = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 10000, 'cobrado' => 9500]]);
        $acima = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 10000, 'cobrado' => 9499]]);

        $this->assertFalse($noLimite->excede(5.0), '5% com limite de 5% cabe.');
        $this->assertTrue($acima->excede(5.0), '5,01% com limite de 5% passa.');
    }

    public function test_limite_nulo_nunca_excede(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 10000, 'cobrado' => 0]]);

        $this->assertTrue($calculo->excede(99.99));
        $this->assertFalse($calculo->excede(null));
    }

    public function test_acrescimo_nunca_excede(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 10000, 'cobrado' => 15000]]);

        $this->assertFalse($calculo->excede(0.0));
    }

    public function test_exigir_dentro_do_limite_explica_o_motivo(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 23000, 'cobrado' => 21000]]);

        try {
            $calculo->exigirDentroDoLimite(5.0);
            $this->fail('Deveria recusar acima do limite.');
        } catch (NegocioException $e) {
            $this->assertSame(
                'O desconto desta venda é de R$ 20,00 (8,7%) e passa do seu limite de 5% (até R$ 11,50). Ajuste os valores ou peça a um administrador para registrar a venda.',
                $e->getMessage(),
            );
        }
    }

    /** 5,001% arredonda para "5%": sem os reais, a recusa diria que 5% passa de 5%. */
    public function test_recusa_no_limite_arredondado_mostra_os_reais(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 100000, 'cobrado' => 94999]]);

        $this->expectException(NegocioException::class);
        $this->expectExceptionMessage('O desconto desta venda é de R$ 50,01 (5%) e passa do seu limite de 5% (até R$ 50,00).');

        $calculo->exigirDentroDoLimite(5.0);
    }

    public function test_exigir_com_limite_zero_fala_do_perfil(): void
    {
        $calculo = CalculoDoDesconto::deLinhasEmCentavos([['tabela' => 10000, 'cobrado' => 9900]]);

        $this->expectException(NegocioException::class);
        $this->expectExceptionMessage('Seu perfil não permite dar desconto. Ajuste os valores ou peça a um administrador para registrar a venda.');

        $calculo->exigirDentroDoLimite(0.0);
    }

    public function test_servico_unico_sem_cobrado_vale_a_tabela(): void
    {
        $servico = new Servico(['valor' => 120.00]);

        $calculo = CalculoDoDesconto::deServicoUnico($servico, null);

        $this->assertSame(120.0, $calculo->tabela());
        $this->assertSame(120.0, $calculo->cobrado());
        $this->assertSame(0.0, $calculo->desconto());
    }

    public function test_servico_unico_com_cobrado_menor(): void
    {
        $calculo = CalculoDoDesconto::deServicoUnico(new Servico(['valor' => 120.00]), 108.00);

        $this->assertSame(12.0, $calculo->desconto());
        $this->assertSame(10.0, $calculo->percentual());
    }

    public function test_etapas_proporcional_sem_sobra(): void
    {
        $pacoteDeTres = new Servico(['valor' => 500.00, 'qtd_etapas' => 3]);
        $pacoteDeCinco = new Servico(['valor' => 500.00, 'qtd_etapas' => 5]);

        $this->assertSame(500.0, CalculoDoDesconto::deEtapas($pacoteDeTres, 3, 500.00)->tabela());
        $this->assertSame(1000.0, CalculoDoDesconto::deEtapas($pacoteDeCinco, 10, 500.00)->tabela());
        $this->assertSame(50.0, CalculoDoDesconto::deEtapas($pacoteDeCinco, 10, 500.00)->percentual());
        $this->assertSame(300.0, CalculoDoDesconto::deEtapas($pacoteDeCinco, 3, 300.00)->tabela());
        $this->assertSame(333.33, CalculoDoDesconto::deEtapas($pacoteDeTres, 2, 333.33)->tabela());
    }

    public function test_etapas_sem_qtd_no_cadastro_e_pacote_fechado(): void
    {
        $servico = new Servico(['valor' => 500.00, 'qtd_etapas' => null]);

        $this->assertSame(500.0, CalculoDoDesconto::deEtapas($servico, 10, 500.00)->tabela());
    }
}
