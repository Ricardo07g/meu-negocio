<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O layout do admin mostra os erros de validacao de duas formas: a lista no topo do conteudo e
 * o SweetAlert "Revise os campos destacados". Uma tela com lugar proprio para os erros (a
 * auditoria, na barra) declara `@section('erros-na-propria-tela')` e fica sem os dois — as
 * demais continuam como sempre.
 */
class ErrosDeValidacaoNoLayoutTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    public function test_tela_comum_mostra_a_lista_e_o_sweetalert_do_layout(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->from(route('clientes.create'))
            ->followingRedirects()
            ->post(route('clientes.store'), ['nome' => ''])
            ->assertOk()
            ->assertSee('Revise os campos destacados');

        $html = (string) $resposta->getContent();
        $this->assertStringContainsString('alert alert-danger alert-dismissible', $html, 'a lista do layout');
        $this->assertMatchesRegularExpression('/<li>[^<]*nome[^<]*<\/li>/i', $html);
    }

    public function test_tela_com_lugar_proprio_nao_repete_o_erro_no_layout(): void
    {
        $this->criarRedeAutenticada();
        $this->get(route('auditoria.index'))->assertOk();

        $resposta = $this->followingRedirects()
            ->get(route('auditoria.index', ['categoria' => 'inexistente']))
            ->assertOk()
            ->assertDontSee('Revise os campos destacados');

        $html = (string) $resposta->getContent();
        $this->assertSame(1, substr_count($html, 'Categoria inválida.'), 'so no alerta da barra');
        $this->assertStringNotContainsString('alert-dismissible', $html, 'sem a lista do layout');
    }
}
