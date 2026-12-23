<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\{ArraySessionHandler, Store};
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * As consultas de fundo (sino, espera do desconto) saem sozinhas a cada poucos segundos e podem cruzar
 * com um envio da pessoa: elas leem a sessao e nao gravam, nem devolvem o cookie dela.
 */
class ConsultaDeFundoNaoGravaSessaoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    private ArraySessionHandler $armazem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarLoja();
        $this->armazem = new class(120) extends ArraySessionHandler
        {
            public int $escritas = 0;

            public int $apagadas = 0;

            public function write($sessionId, $data): bool
            {
                $this->escritas++;

                return parent::write($sessionId, $data);
            }

            public function destroy($sessionId): bool
            {
                $this->apagadas++;

                return parent::destroy($sessionId);
            }
        };
    }

    private function sessao(): Store
    {
        return $this->app['session']->driver();
    }

    public function test_sino_e_situacao_do_pedido_leem_a_sessao_e_nao_gravam(): void
    {
        $pedido = $this->pedidoDoVendedor();
        $this->sessao()->setHandler($this->armazem);
        $cookie = (string) config('session.cookie');

        $this->getJson(route('vendas.aprovacao.situacao', $pedido->id))->assertOk()->assertCookieMissing($cookie);
        $this->entrarComo($this->gerente);
        $this->getJson(route('sino.pendencias'))->assertOk()->assertCookieMissing($cookie);

        $this->assertSame(0, $this->armazem->escritas);
        $this->assertSame(0, $this->armazem->apagadas);
        $this->assertSame($this->armazem, $this->sessao()->getHandler(), 'As outras requisicoes voltam a gravar.');
    }

    public function test_as_outras_telas_continuam_gravando(): void
    {
        $this->entrarComo($this->gerente);
        $this->sessao()->setHandler($this->armazem);

        $this->get(route('dashboard'))->assertOk()->assertCookie((string) config('session.cookie'));

        $this->assertSame(1, $this->armazem->escritas);
    }
}
