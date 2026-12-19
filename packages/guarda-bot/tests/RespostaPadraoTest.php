<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Route;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\{Decisao, NivelDeRisco};
use Ricardo07g\GuardaBot\Respostas\RespostaPadrao;

class RespostaPadraoTest extends TestCase
{
    private function resposta(Request $request, Decisao $decisao): mixed
    {
        return (new RespostaPadrao)->responder($request, $decisao, NivelDeRisco::Alto);
    }

    public function test_o_binding_padrao_e_a_resposta_padrao(): void
    {
        $this->assertInstanceOf(RespostaPadrao::class, $this->app->make(RespostaADecisao::class));
    }

    public function test_permitir_e_exigir_verificacao_nao_respondem(): void
    {
        $request = Request::create('/x', 'GET');

        $this->assertNull($this->resposta($request, Decisao::Permitir));
        $this->assertNull($this->resposta($request, Decisao::ExigirVerificacao));
    }

    public function test_recusar_para_quem_espera_json_responde_429_com_a_mensagem(): void
    {
        $request = Request::create('/x', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

        $resposta = $this->resposta($request, Decisao::Recusar);

        $this->assertInstanceOf(JsonResponse::class, $resposta);
        $this->assertSame(429, $resposta->getStatusCode());
        $this->assertSame(['message' => config('guarda-bot.mensagem')], $resposta->getData(true));
    }

    public function test_recusar_em_metodo_seguro_responde_429_em_texto_puro(): void
    {
        $resposta = $this->resposta(Request::create('/x', 'GET'), Decisao::Recusar);

        $this->assertSame(429, $resposta->getStatusCode());
        $this->assertSame(config('guarda-bot.mensagem'), $resposta->getContent());
        $this->assertStringStartsWith('text/plain', (string) $resposta->headers->get('Content-Type'));
    }

    public function test_recusar_em_post_nao_devolve_os_campos_do_pacote(): void
    {
        Route::middleware('web')->post('/enviar', fn (Request $request) => (new RespostaPadrao)
            ->responder($request, Decisao::Recusar, NivelDeRisco::Alto));

        $this->from('/formulario')
            ->post('/enviar', ['nome' => 'Ana', 'website' => '', 'guarda_bot_t' => 'carimbo', 'guarda_bot_s' => 'carga'], ['X-CSRF-TOKEN' => 'x'])
            ->assertRedirect('/formulario')
            ->assertSessionHasInput('nome', 'Ana')
            ->assertSessionMissing('_old_input.website')
            ->assertSessionMissing('_old_input.guarda_bot_t')
            ->assertSessionMissing('_old_input.guarda_bot_s');
    }

    public function test_recusar_em_post_volta_com_erro_e_sem_a_senha(): void
    {
        Route::middleware('web')->post('/enviar', fn (Request $request) => (new RespostaPadrao)
            ->responder($request, Decisao::Recusar, NivelDeRisco::Alto));

        $this->from('/formulario')
            ->post('/enviar', ['nome' => 'Ana', 'password' => 'segredo', 'current_password' => 'outro'], ['X-CSRF-TOKEN' => 'x'])
            ->assertRedirect('/formulario')
            ->assertSessionHasErrors(['guarda_bot' => config('guarda-bot.mensagem')])
            ->assertSessionHasInput('nome', 'Ana')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.current_password');
    }
}
