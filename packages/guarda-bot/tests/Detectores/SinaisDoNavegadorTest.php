<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests\Detectores;

use PHPUnit\Framework\Attributes\DataProvider;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Carimbo, Sinal};
use Ricardo07g\GuardaBot\Detectores\SinaisDoNavegador;
use Ricardo07g\GuardaBot\Tests\TestCase;

class SinaisDoNavegadorTest extends TestCase
{
    /**
     * @param  array<string, string>  $dados
     * @param  array<string, string>  $cabecalhosExtras
     * @return list<string>
     */
    private function motivos(array $dados, string $metodo = 'POST', ?string $token = self::TOKEN, array $cabecalhosExtras = []): array
    {
        $request = $this->requisicao($this->cabecalhosDeNavegador() + $cabecalhosExtras, $dados, $metodo, tokenDaSessao: $token);

        return array_map(fn (Sinal $s): string => $s->motivo, app(SinaisDoNavegador::class)->avaliar($request));
    }

    public function test_formulario_com_carga_valida_de_humano_nao_gera_sinal(): void
    {
        $this->assertSame([], $this->motivos($this->sinais(['a' => [], 'i' => ['c' => 3, 's' => 0]])));
    }

    public function test_post_sem_carga_e_sem_prova_js(): void
    {
        $this->assertSame(['sem_prova_js'], $this->motivos(['email' => 'a@b.c']));
    }

    public function test_get_de_navegacao_nao_e_avaliado(): void
    {
        $this->assertSame([], $this->motivos([], 'GET'));
    }

    public function test_ajax_com_cabecalho_e_avaliado(): void
    {
        $valida = $this->sinais()[config('guarda-bot.sinais_navegador.campo')];

        $this->assertSame([], $this->motivos([], 'GET', cabecalhosExtras: ['X-Guarda-Bot' => $valida]));
        $this->assertSame(['prova_js_invalida'], $this->motivos([], 'GET', cabecalhosExtras: ['X-Guarda-Bot' => 'lixo!!']));
    }

    public function test_prova_que_nao_bate_com_o_desafio_e_invalida(): void
    {
        $this->assertSame(['prova_js_invalida'], $this->motivos($this->sinais(['p' => hash('sha256', 'outro')])));
    }

    public function test_desafio_de_outra_sessao_invalida_a_prova(): void
    {
        $this->assertSame(['prova_js_invalida'], $this->motivos($this->sinais(token: 'token-de-outra-sessao')));
    }

    public function test_desafio_vencido_nao_invalida_a_prova(): void
    {
        $carimbo = app(Carimbo::class)->gerar(now()->subHours(5)->getTimestampMs(), self::TOKEN);
        $dados = $this->sinais(['d' => $carimbo, 'p' => hash('sha256', $carimbo)]);

        $this->assertSame([], $this->motivos($dados));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cargasMalformadas(): array
    {
        return [
            'nao base64url' => ['nao-base64!!'],
            'nao json' => [self::base64url('nao json')],
            'json lista' => [self::base64url('[]')],
            'json escalar' => [self::base64url('42')],
            'p inteiro' => [self::base64url('{"v":1,"d":"x","p":1}')],
            'a nao lista' => [self::base64url('{"v":1,"d":"x","p":"y","a":"webdriver"}')],
            'i com tipo errado' => [self::base64url('{"v":1,"d":"x","p":"y","i":{"c":"3","s":0}}')],
            'grande demais' => [str_repeat('a', 5000)],
        ];
    }

    #[DataProvider('cargasMalformadas')]
    public function test_carga_malformada_e_invalida_sem_excecao(string $carga): void
    {
        $this->assertSame(['prova_js_invalida'], $this->motivos(['guarda_bot_s' => $carga]));
    }

    public function test_carga_valida_inflada_acima_do_tamanho_maximo_e_invalida(): void
    {
        // Carga bem formada, com prova certa, inflada com bandeiras desconhecidas
        // (que seriam ignoradas): so a checagem de tamanho a recusa.
        $carga = $this->sinais(['a' => array_fill(0, 400, 'bandeira-desconhecida')])[config('guarda-bot.sinais_navegador.campo')];
        $this->assertGreaterThan((int) config('guarda-bot.sinais_navegador.tamanho_maximo'), strlen($carga));

        $this->assertSame(['prova_js_invalida'], $this->motivos(['guarda_bot_s' => $carga]));
        $this->assertSame(['prova_js_invalida'], $this->motivos([], 'GET', cabecalhosExtras: ['X-Guarda-Bot' => $carga]));

        config(['guarda-bot.sinais_navegador.tamanho_maximo' => 100000]);
        $this->assertSame([], $this->motivos(['guarda_bot_s' => $carga]), 'sem o limite, a mesma carga seria aceita');
    }

    public function test_a_mesma_prova_reaproveitada_na_mesma_sessao_e_aceita(): void
    {
        // A prova nao e de uso unico: mostra que o script rodou (ou foi imitado)
        // nesta sessao, nao que cada envio veio de uma pessoa.
        $dados = $this->sinais(['i' => ['c' => 3, 's' => 0]]);

        $this->assertSame([], $this->motivos($dados));
        $this->travel(10)->minutes();
        $this->assertSame([], $this->motivos($dados));
    }

    public function test_sem_sessao_a_prova_continua_valida(): void
    {
        $this->assertSame([], $this->motivos($this->sinais(token: null), token: null));
    }

    public function test_webdriver_ou_artefato_e_navegador_automatizado(): void
    {
        $this->assertSame(['navegador_automatizado'], $this->motivos($this->sinais(['a' => ['webdriver', 'artefato']])));
    }

    public function test_headless_ou_incoerencia_e_ambiente_incoerente(): void
    {
        $this->assertSame(['ambiente_incoerente'], $this->motivos($this->sinais(['a' => ['headless', 'incoerente']])));
    }

    public function test_bandeira_desconhecida_e_ignorada(): void
    {
        $this->assertSame([], $this->motivos($this->sinais(['a' => ['qualquer-coisa']])));
    }

    public function test_envio_sem_nenhuma_interacao_confiavel_e_sinalizado(): void
    {
        $dados = $this->sinais(['i' => ['c' => 0, 's' => 0]]);

        $this->assertSame(['sem_interacao'], $this->motivos($dados));
        $this->assertSame([], $this->motivos([], 'GET', cabecalhosExtras: ['X-Guarda-Bot' => $dados['guarda_bot_s']]));
    }

    public function test_clique_sintetico_no_envio_e_sinalizado(): void
    {
        $this->assertSame(['eventos_sinteticos'], $this->motivos($this->sinais(['i' => ['c' => 2, 's' => 1]])));
    }

    public function test_tem_modo_proprio(): void
    {
        $this->assertSame('sinais_navegador.modo', app(SinaisDoNavegador::class)->chaveDoModo());
    }

    public function test_em_observar_nao_muda_o_score_do_post_publico(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'observar']);

        $veredito = app(AvaliadorDeRisco::class)->avaliar(
            $this->requisicao($this->cabecalhosDeNavegador(), $this->armadilha(), tokenDaSessao: self::TOKEN),
        );

        $this->assertSame(0, $veredito->motivos['sem_prova_js']);
        $this->assertSame(0, $veredito->score);
    }
}
