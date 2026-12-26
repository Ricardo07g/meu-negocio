<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\{DB, Route};
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Paginas de erro no visual novo (direcao C, escolhida pelo dono): numero grande, titulo, explicacao
 * e botoes escritos que funcionam sem JavaScript. O publico inclui idosos — toda pagina tem uma
 * saida — e a do 500 precisa abrir justamente quando o banco cai.
 */
class PaginasDeErroTest extends TestCase
{
    private const MOTIVO_DA_POLICY = 'Somente um administrador atribui ou altera o perfil Admin.';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->get('/_teste/erro/{codigo}', fn (string $codigo) => abort((int) $codigo));
        Route::middleware('web')->get('/_teste/negado-com-motivo', fn () => throw new AuthorizationException(self::MOTIVO_DA_POLICY));
        Route::middleware('web')->get('/_teste/negado-sem-motivo', fn () => throw new AuthorizationException);
        Route::middleware('web')->get('/_teste/quebra', fn () => throw new RuntimeException('detalhe interno do servidor'));
        Route::middleware('web')->get('/_teste/link-vencido', fn () => throw new InvalidSignatureException);
        Route::middleware('web')->get('/_teste/negado-por-mensagem-solta', fn () => abort(403, 'Mensagem interna solta'));
        Route::middleware('web')->get('/_teste/nao-achado-com-mensagem', fn () => abort(404, 'Tipo de venda inválido'));
        Route::middleware('web')->get('/_teste/pedido-com-mensagem', fn () => abort(400, 'Detalhe do pedido'));
        Route::middleware('web')->post('/_teste/envio/{codigo}', fn (string $codigo) => abort((int) $codigo));
    }

    /**
     * @return array<string, array{int, string, string, list<string>}>
     */
    public static function paginas(): array
    {
        return [
            '401' => [401, 'Entre para continuar', 'Sua sessão terminou. Entre de novo para seguir de onde parou.', ['Entrar']],
            '402' => [402, 'Este recurso é do plano Pro', 'Fale com o administrador da conta para liberar.', ['Ir para o início']],
            '403' => [403, 'Esta página não está liberada para você', 'Se precisar dela, fale com o administrador da conta.', ['Ir para o início']],
            '404' => [404, 'Não encontramos esta página', 'O endereço pode ter mudado, ou o que você procurava foi removido.', ['Ir para o início']],
            '419' => [419, 'A página ficou muito tempo aberta', 'Por segurança, ela expirou. Volte e tente de novo; talvez seja preciso preencher outra vez.', ['Ir para o início']],
            '429' => [429, 'Muitas tentativas seguidas', 'Aguarde um minuto e tente de novo.', ['Ir para o início']],
            '500' => [500, 'Algo deu errado do nosso lado', 'Não foi nada que você fez. Tente de novo em instantes.', ['Tentar de novo', 'Ir para o início']],
            '503' => [503, 'Estamos em manutenção', 'O sistema volta em instantes. Tente de novo daqui a pouco.', ['Tentar de novo']],
            '400 (sem página própria)' => [400, 'Não foi possível concluir o pedido', 'Volte e tente de novo.', ['Ir para o início']],
            '502 (sem página própria)' => [502, 'Algo deu errado do nosso lado', 'Não foi nada que você fez. Tente de novo em instantes.', ['Tentar de novo', 'Ir para o início']],
        ];
    }

    /**
     * Sem pagina anterior (ninguem veio de outra tela), o "Voltar" nao aparece: os botoes listados
     * sao os unicos, na ordem — o primeiro e o principal.
     *
     * @param  list<string>  $botoes
     */
    #[DataProvider('paginas')]
    public function test_cada_erro_tem_titulo_explicacao_e_botoes_escritos(int $codigo, string $titulo, string $explicacao, array $botoes): void
    {
        $resposta = $this->get("/_teste/erro/{$codigo}")->assertStatus($codigo);
        $html = (string) $resposta->getContent();

        $resposta->assertSee('<title>'.e($titulo).' · '.e((string) config('app.name')).'</title>', false)
            ->assertSee('<h1 class="mn-erro-titulo">'.e($titulo).'</h1>', false)
            ->assertSee($explicacao)
            ->assertSee('Erro '.$codigo)
            ->assertSee('data-erro-numero>'.$codigo.'<', false)
            ->assertSee('css/mn-tokens.css', false)
            ->assertSee('css/mn-erro.css', false)
            ->assertDontSee('<script', false);

        preg_match_all('/<a [^>]*data-erro-botao[^>]*>.*?<span>(.*?)<\/span>/s', $html, $achados);
        $this->assertSame(array_map('e', $botoes), $achados[1], 'Os botoes, na ordem.');
        $this->assertSame(1, substr_count($html, 'mn-erro-botao-primario'), 'Um botao principal so.');
        $this->assertMatchesRegularExpression('/<a [^>]*mn-erro-botao-primario[^>]*>.*?<span>'.preg_quote(e($botoes[0]), '/').'<\/span>/s', $html);
    }

    public function test_403_mostra_o_motivo_dado_pelo_sistema(): void
    {
        $this->get('/_teste/negado-com-motivo')
            ->assertForbidden()
            ->assertSee('Esta página não está liberada para você')
            ->assertSee(self::MOTIVO_DA_POLICY)
            ->assertDontSee('Se precisar dela, fale com o administrador da conta.');
    }

    public function test_403_sem_motivo_usa_a_explicacao_padrao_em_portugues(): void
    {
        $this->get('/_teste/negado-sem-motivo')
            ->assertForbidden()
            ->assertSee('Se precisar dela, fale com o administrador da conta.')
            ->assertDontSee('This action is unauthorized')
            ->assertDontSee('Você não tem permissão para fazer isso.');
    }

    public function test_inicio_leva_a_pagina_inicial_e_entrar_leva_ao_login(): void
    {
        $this->assertBotao($this->get('/_teste/erro/404'), 'inicio', url('/'));
        $this->assertBotao($this->get('/_teste/erro/401'), 'entrar', route('login'));
    }

    public function test_voltar_leva_a_pagina_anterior_do_sistema(): void
    {
        $anterior = url('/clientes?q=ana');

        $resposta = $this->get('/_teste/erro/404', ['Referer' => $anterior]);

        $this->assertBotao($resposta, 'voltar', $anterior);
        $resposta->assertSee('Voltar à página anterior');
    }

    public function test_voltar_nunca_leva_para_outro_site(): void
    {
        // Montados a partir do endereco do sistema: comecam igual a ele e levam a outro lugar.
        $daqui = rtrim(url('/'), '/');

        foreach ([
            'https://outro.example/pagina',
            $daqui.'.outro.example/pagina',
            $daqui.'@outro.example/pagina',
            $daqui.'0/outro.example',
            '//outro.example/pagina',
            'javascript:alert(1)',
        ] as $anterior) {
            $this->get('/_teste/erro/404', ['Referer' => $anterior])
                ->assertNotFound()
                ->assertDontSee('outro.example')
                ->assertDontSee('javascript:', false)
                ->assertDontSee('data-erro-botao="voltar"', false);
        }
    }

    public function test_voltar_para_o_mesmo_endereco_do_erro_nao_aparece(): void
    {
        $this->get('/_teste/erro/404', ['Referer' => url('/_teste/erro/404')])
            ->assertDontSee('data-erro-botao="voltar"', false);
    }

    public function test_419_volta_ao_formulario_para_tentar_de_novo(): void
    {
        $formulario = url('/clientes/create');

        $resposta = $this->get('/_teste/erro/419', ['Referer' => $formulario]);

        $this->assertBotao($resposta, 'voltar_tentar', $formulario);
        $this->assertMatchesRegularExpression(
            '/<a [^>]*mn-erro-botao-primario[^>]*data-erro-botao="voltar_tentar"/',
            (string) $resposta->getContent(),
            'Com a pagina anterior, "Voltar e tentar de novo" e o botao principal.'
        );
    }

    public function test_tentar_de_novo_recarrega_o_mesmo_endereco(): void
    {
        $this->assertBotao($this->get('/_teste/erro/500?pagina=2'), 'tentar', url('/_teste/erro/500?pagina=2'));
    }

    public function test_erro_inesperado_mostra_a_pagina_500_sem_o_detalhe(): void
    {
        config(['app.debug' => false]);

        $this->get('/_teste/quebra')
            ->assertStatus(500)
            ->assertSee('Algo deu errado do nosso lado')
            ->assertDontSee('detalhe interno do servidor');
    }

    public function test_pagina_500_abre_mesmo_sem_banco(): void
    {
        config(['database.default' => 'conexao-que-nao-existe']);
        DB::purge();
        (new RegisterErrorViewPaths)();

        $html = view('errors::500', ['exception' => new HttpException(500)])->render();

        $this->assertStringContainsString('<h1 class="mn-erro-titulo">Algo deu errado do nosso lado</h1>', $html);
    }

    /** `php artisan down --render="errors::503"` monta a pagina sem excecao nenhuma. */
    public function test_manutencao_monta_a_pagina_sem_excecao(): void
    {
        (new RegisterErrorViewPaths)();

        $html = view('errors::503')->render();

        $this->assertStringContainsString('<h1 class="mn-erro-titulo">Estamos em manutenção</h1>', $html);
    }

    public function test_rota_que_nao_existe_mostra_o_404_novo(): void
    {
        $this->get('/endereco-que-nao-existe')
            ->assertNotFound()
            ->assertSee('Não encontramos esta página')
            ->assertSee('data-erro-numero>404<', false);
    }

    /** 6a senha errada no login: o POST volta 429 e o Referer e o proprio /login (o formulario). */
    public function test_voltar_aparece_no_erro_de_um_envio_do_proprio_formulario(): void
    {
        $formulario = url('/_teste/envio/429');

        $resposta = $this->post('/_teste/envio/429', [], ['Referer' => $formulario])->assertStatus(429);

        $this->assertBotao($resposta, 'voltar', $formulario);
    }

    public function test_tentar_de_novo_num_envio_volta_ao_formulario_sem_reenviar(): void
    {
        $formulario = url('/clientes/create');

        $resposta = $this->post('/_teste/envio/500', [], ['Referer' => $formulario])->assertStatus(500);

        $this->assertBotao($resposta, 'tentar', $formulario);
        $resposta->assertDontSee('href="'.e(url('/_teste/envio/500')).'"', false);
    }

    public function test_envio_sem_pagina_anterior_ainda_tem_uma_saida(): void
    {
        $resposta = $this->post('/_teste/envio/503')->assertStatus(503);

        $resposta->assertDontSee('data-erro-botao="tentar"', false);
        $this->assertBotao($resposta, 'inicio', url('/'));
    }

    public function test_link_vencido_explica_em_portugues(): void
    {
        $this->get('/_teste/link-vencido')
            ->assertForbidden()
            ->assertSee('<h1 class="mn-erro-titulo">Este link não vale mais</h1>', false)
            ->assertSee('Ele venceu ou já foi usado. Peça um novo link e tente de novo.')
            ->assertDontSee('Invalid signature');
    }

    /** So o motivo da Policy (AuthorizationException) vai para a tela; mensagem solta do abort, nao. */
    public function test_403_com_mensagem_que_nao_veio_da_policy_usa_o_texto_padrao(): void
    {
        $this->get('/_teste/negado-por-mensagem-solta')
            ->assertForbidden()
            ->assertSee('Se precisar dela, fale com o administrador da conta.')
            ->assertDontSee('Mensagem interna solta');
    }

    public function test_mensagem_de_outros_codigos_nunca_vai_para_a_tela(): void
    {
        $this->get('/_teste/nao-achado-com-mensagem')
            ->assertNotFound()
            ->assertSee('O endereço pode ter mudado, ou o que você procurava foi removido.')
            ->assertDontSee('Tipo de venda inválido');
        $this->get('/_teste/pedido-com-mensagem')
            ->assertStatus(400)
            ->assertSee('Volte e tente de novo.')
            ->assertDontSee('Detalhe do pedido');
    }

    /** Sem Referer (o navegador pode nao mandar), a pagina anterior vem da sessao — com a mesma trava. */
    public function test_voltar_pela_sessao_so_aceita_pagina_do_sistema(): void
    {
        $anterior = url('/clientes');
        $this->assertBotao(
            $this->withSession(['_previous' => ['url' => $anterior]])->get('/_teste/erro/404'),
            'voltar',
            $anterior
        );

        $this->withSession(['_previous' => ['url' => 'https://outro.example/pagina']])
            ->get('/_teste/erro/404')
            ->assertDontSee('outro.example')
            ->assertDontSee('data-erro-botao="voltar"', false);
    }

    private function assertBotao(TestResponse $resposta, string $chave, string $href): void
    {
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(e($href), '/').'"[^>]*data-erro-botao="'.$chave.'"/',
            (string) $resposta->getContent(),
            "Botao {$chave} apontando para {$href}."
        );
    }
}
