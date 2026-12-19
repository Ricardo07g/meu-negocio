<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Sinal};
use Ricardo07g\GuardaBot\Contratos\{Detector, TemModoProprio};
use Ricardo07g\GuardaBot\Veredito;
use stdClass;

class AvaliadorDeRiscoTest extends TestCase
{
    private function avaliar(Request $request): Veredito
    {
        return app(AvaliadorDeRisco::class)->avaliar($request);
    }

    public function test_navegador_real_com_formulario_legitimo_tem_score_zero(): void
    {
        $veredito = $this->avaliar($this->requisicao($this->cabecalhosDeNavegador(), $this->armadilha() + $this->sinais(), tokenDaSessao: self::TOKEN));

        $this->assertSame(0, $veredito->score);
        $this->assertTrue($veredito->limpo());
        $this->assertFalse($veredito->deveBloquear());
    }

    public function test_sinal_isolado_abaixo_do_limiar_nao_bloqueia(): void
    {
        // Gerenciador de senha: formulario enviado rapido, de resto tudo certo.
        $veredito = $this->avaliar($this->requisicao($this->cabecalhosDeNavegador(), $this->armadilha(segundosAtras: 0) + $this->sinais(), tokenDaSessao: self::TOKEN));

        $this->assertSame(['envio_rapido' => 40], $veredito->motivos);
        $this->assertFalse($veredito->deveBloquear());
    }

    public function test_soma_de_sinais_fracos_cruza_o_limiar(): void
    {
        // UA de Chrome copiado por script: sem Accept-Language e postando na hora.
        $cabecalhos = $this->cabecalhosDeNavegador();
        unset($cabecalhos['Accept-Language']);

        $veredito = $this->avaliar($this->requisicao($cabecalhos, $this->armadilha(segundosAtras: 0) + $this->sinais(), tokenDaSessao: self::TOKEN));

        $this->assertSame(70, $veredito->score);
        $this->assertTrue($veredito->deveBloquear());
    }

    public function test_score_tem_teto_de_100(): void
    {
        $veredito = $this->avaliar($this->requisicao(
            ['User-Agent' => 'curl/8.5.0'],
            $this->armadilha(segundosAtras: 0, honeypot: 'spam'), tokenDaSessao: self::TOKEN,
        ));

        $this->assertSame(100, $veredito->score);
    }

    public function test_peso_da_config_prevalece_sobre_o_sugerido_pelo_detector(): void
    {
        config([
            'guarda-bot.detectores' => [DetectorDeTeste::class],
            'guarda-bot.pesos.sinal_de_teste' => 5,
        ]);

        $this->assertSame(['sinal_de_teste' => 5], $this->avaliar($this->requisicao([]))->motivos);
    }

    public function test_detector_proprio_sem_peso_na_config_usa_o_peso_sugerido(): void
    {
        config(['guarda-bot.detectores' => [DetectorDeTeste::class]]);

        $this->assertSame(['sinal_de_teste' => 55], $this->avaliar($this->requisicao([]))->motivos);
    }

    public function test_detector_com_modo_proprio_em_observar_registra_o_motivo_com_peso_zero(): void
    {
        config(['guarda-bot.detectores' => [DetectorComModoProprio::class], 'guarda-bot.sinais_navegador.modo' => 'observar']);

        $veredito = $this->avaliar($this->requisicao([]));

        $this->assertSame(['x' => 0], $veredito->motivos);
        $this->assertSame(0, $veredito->score);
        $this->assertFalse($veredito->limpo());
    }

    public function test_score_se_ativo_usa_o_peso_configurado_mesmo_em_observar(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'observar']);

        $veredito = app(AvaliadorDeRisco::class)->avaliar($this->requisicao([]), [DetectorComModoProprio::class, DetectorDeTeste::class]);

        $this->assertSame(55, $veredito->score);
        $this->assertSame(100, $veredito->scoreSeAtivo, 'soma 105 com teto de 100');
    }

    public function test_score_se_ativo_e_o_score_quando_tudo_esta_ativo(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'ativo']);

        $veredito = app(AvaliadorDeRisco::class)->avaliar($this->requisicao([]), [DetectorComModoProprio::class]);

        $this->assertSame(50, $veredito->score);
        $this->assertSame(50, $veredito->scoreSeAtivo);
    }

    public function test_veredito_montado_a_mao_tem_score_se_ativo_igual_ao_score(): void
    {
        $this->assertSame(30, (new Veredito(30, ['sem_sec_fetch' => 30], 70))->scoreSeAtivo);
        $this->assertSame(70, (new Veredito(30, ['sem_sec_fetch' => 30], 70, scoreSeAtivo: 70))->scoreSeAtivo);
    }

    public function test_detector_com_modo_proprio_desligado_nao_roda(): void
    {
        config(['guarda-bot.detectores' => [DetectorComModoProprio::class], 'guarda-bot.sinais_navegador.modo' => 'desligado']);

        $this->assertSame([], $this->avaliar($this->requisicao([]))->motivos);
    }

    public function test_detector_com_modo_proprio_ativo_usa_o_peso(): void
    {
        config(['guarda-bot.detectores' => [DetectorComModoProprio::class], 'guarda-bot.sinais_navegador.modo' => 'ativo']);

        $this->assertSame(['x' => 50], $this->avaliar($this->requisicao([]))->motivos);
    }

    public function test_lista_de_detectores_pode_ser_passada_na_chamada(): void
    {
        config(['guarda-bot.detectores' => [DetectorDeTeste::class], 'guarda-bot.sinais_navegador.modo' => 'ativo']);

        $veredito = app(AvaliadorDeRisco::class)->avaliar($this->requisicao([]), [DetectorComModoProprio::class]);

        $this->assertSame(['x' => 50], $veredito->motivos);
    }

    public function test_motivo_repetido_mantem_o_maior_peso_independente_da_ordem(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'observar']);

        foreach ([[DetectorSemModoX::class, DetectorComModoProprio::class], [DetectorComModoProprio::class, DetectorSemModoX::class]] as $ordem) {
            $veredito = app(AvaliadorDeRisco::class)->avaliar($this->requisicao([]), $ordem);

            $this->assertSame(['x' => 50], $veredito->motivos);
            $this->assertSame(50, $veredito->score);
        }
    }

    public function test_classe_que_nao_e_detector_e_recusada(): void
    {
        config(['guarda-bot.detectores' => [stdClass::class]]);

        $this->expectException(InvalidArgumentException::class);

        $this->avaliar($this->requisicao([]));
    }
}

class DetectorDeTeste implements Detector
{
    public function avaliar(Request $request): array
    {
        return [new Sinal('sinal_de_teste', 55)];
    }
}

class DetectorComModoProprio implements Detector, TemModoProprio
{
    public function chaveDoModo(): string
    {
        return 'sinais_navegador.modo';
    }

    public function avaliar(Request $request): array
    {
        return [new Sinal('x', 50)];
    }
}

class DetectorSemModoX implements Detector
{
    public function avaliar(Request $request): array
    {
        return [new Sinal('x', 50)];
    }
}
