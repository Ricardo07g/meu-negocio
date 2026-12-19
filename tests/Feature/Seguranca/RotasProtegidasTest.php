<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * GuardaBot nas rotas e telas sensiveis (parte 2, fase B): quem avalia a sessao, quem conta
 * volume e quem pede "confirme que e voce". A tabela confere a LIGACAO nas rotas reais; o
 * comportamento de cada middleware tem teste proprio (pacote, ConfirmacaoDeIdentidadeTest,
 * PoliticaDeRespostaTest) e o volume ponta a ponta mora no VolumeNasRotasTest.
 *
 * Os limites conferidos aqui sao os padroes de config/seguranca.php (`volume`).
 */
class RotasProtegidasTest extends TestCase
{
    use RefreshDatabase;

    private const VOLUME_CLIENTES = 'guarda-bot.volume:clientes,150,500,600';

    private const VOLUME_EXPORTACOES = 'guarda-bot.volume:exportacoes,10,30,3600';

    private const VOLUME_USUARIOS = 'guarda-bot.volume:usuarios,60,200,600';

    /** @return list<string> */
    private function middlewares(string $rota): array
    {
        $registrada = Route::getRoutes()->getByName($rota);

        $this->assertNotNull($registrada, "A rota {$rota} nao existe.");

        return array_values(array_map('strval', $registrada->gatherMiddleware()));
    }

    /**
     * Todos os esperados presentes, nesta ordem relativa (outros podem estar no meio).
     *
     * @param  list<string>  $rotas
     * @param  list<string>  $esperados
     */
    private function assertMiddlewaresEmOrdem(array $rotas, array $esperados): void
    {
        foreach ($rotas as $rota) {
            $middlewares = $this->middlewares($rota);
            $anterior = -1;

            foreach ($esperados as $esperado) {
                $posicao = array_search($esperado, $middlewares, true);

                $this->assertNotFalse($posicao, "{$rota} sem {$esperado}. Tem: ".implode(', ', $middlewares));
                $this->assertGreaterThan($anterior, $posicao, "{$rota}: {$esperado} fora de ordem. Tem: ".implode(', ', $middlewares));

                $anterior = $posicao;
            }
        }
    }

    /**
     * @param  list<string>  $rotas
     */
    private function assertSemMiddleware(array $rotas, string $middleware): void
    {
        foreach ($rotas as $rota) {
            $this->assertNotContains($middleware, $this->middlewares($rota), "{$rota} nao deveria ter {$middleware}.");
        }
    }

    // ---------------------------------------------------------------- tabela de rotas

    public function test_rotas_de_clientes_tem_sessao_e_volume(): void
    {
        $this->assertMiddlewaresEmOrdem([
            'clientes.index', 'clientes.create', 'clientes.store', 'clientes.show',
            'clientes.edit', 'clientes.update', 'clientes.destroy',
            'clientes.buscar', 'clientes.carteira', 'clientes.carteira.analisar',
        ], ['guarda-bot.sessao', self::VOLUME_CLIENTES]);

        // O limite proprio da analise por IA continua.
        $this->assertContains('throttle:10,1', $this->middlewares('clientes.carteira.analisar'));

        // Cliente e consulta do dia a dia: nada de "confirme que e voce".
        $this->assertSemMiddleware(['clientes.index', 'clientes.buscar', 'clientes.edit', 'clientes.update'], 'confirmar.identidade');
    }

    public function test_exportacoes_pedem_confirmacao_e_contam_volume(): void
    {
        $this->assertMiddlewaresEmOrdem(
            ['contas.exportar', 'contas.exportacoes.baixar'],
            ['verificar.plano:financeiro', 'confirmar.identidade', 'guarda-bot.sessao', self::VOLUME_EXPORTACOES],
        );

        $this->assertMiddlewaresEmOrdem(
            ['auditoria.exportar', 'auditoria.pdf'],
            ['confirmar.identidade', self::VOLUME_EXPORTACOES],
        );

        // O balde proprio da geracao do arquivo continua.
        foreach (['auditoria.exportar', 'auditoria.pdf'] as $rota) {
            $this->assertContains('throttle:10,1,auditoria-exportar', $this->middlewares($rota));
        }

        // O status e consultado pela tela a cada 4 s enquanto ha exportacao processando: contar
        // volume ali estouraria o balde de quem so esta esperando o arquivo.
        $this->assertSemMiddleware(['contas.exportacoes.status', 'contas.extrato'], self::VOLUME_EXPORTACOES);
    }

    public function test_acoes_criticas_pedem_confirmacao(): void
    {
        $this->assertMiddlewaresEmOrdem([
            'usuarios.create', 'usuarios.store', 'usuarios.edit', 'usuarios.update', 'usuarios.destroy',
            'usuarios.redefinir-2fa', 'usuarios.reativar',
            'perfis-acesso.create', 'perfis-acesso.store', 'perfis-acesso.edit', 'perfis-acesso.update', 'perfis-acesso.destroy',
            'perfil.senha', 'rede.exigir-2fa',
        ], ['confirmar.identidade']);

        // Meu Perfil: so pergunta quando o e-mail muda.
        $this->assertMiddlewaresEmOrdem(['perfil.atualizar'], ['confirmar.identidade:email']);
        $this->assertSemMiddleware(['perfil.atualizar'], 'confirmar.identidade');

        // Listar e abrir usuario conta volume; abrir para editar tambem confirma.
        $this->assertMiddlewaresEmOrdem(['usuarios.index'], [self::VOLUME_USUARIOS]);
        $this->assertMiddlewaresEmOrdem(['usuarios.edit'], ['confirmar.identidade', self::VOLUME_USUARIOS]);

        // Consultar nao pede confirmacao.
        $this->assertSemMiddleware(['usuarios.index', 'perfis-acesso.index', 'perfis-acesso.show', 'perfil.index'], 'confirmar.identidade');

        // Desligar o 2FA e gerar codigos novos ja conferem a senha na propria acao.
        $this->assertSemMiddleware(['perfil.dois-fatores.desativar', 'perfil.dois-fatores.codigos'], 'confirmar.identidade');

        // Sem laco: a propria tela, o logout e a verificacao de e-mail nunca pedem confirmacao.
        $this->assertSemMiddleware(
            ['identidade.confirmar', 'identidade.confirmar.enviar', 'logout', 'verificacao.aviso', 'verificacao.verificar', 'verificacao.reenviar'],
            'confirmar.identidade',
        );
    }

    // ---------------------------------------------------------------- comportamento

    public function test_tela_logada_carrega_o_script_dos_sinais(): void
    {
        config(['guarda-bot.sinais_navegador.modo' => 'observar']);
        $this->criarRedeAutenticada();

        foreach ([route('dashboard'), route('clientes.index'), route('perfil.index')] as $url) {
            // Antes do mn-admin.js, que leva o cabecalho dos sinais as chamadas AJAX.
            $this->get($url)
                ->assertOk()
                ->assertSeeInOrder([route('guarda-bot.sinais'), 'js/mn-admin.js'], escape: false);
        }
    }

    public function test_sinais_desligados_a_tela_logada_fica_sem_o_script(): void
    {
        $this->criarRedeAutenticada();

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('guarda-bot.sinais'), escape: false)
            ->assertSee('js/mn-admin.js', escape: false);
    }

    public function test_confirmacao_ativa_pede_identidade_nas_rotas_reais(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);
        $admin = $this->criarRedeAutenticada()['usuario'];

        // Meu Perfil sem trocar o e-mail (o campo do formulario real): salva direto.
        $this->post(route('perfil.atualizar'), ['nome' => 'Nome Novo', 'email' => $admin->email])
            ->assertRedirect(route('perfil.index'));
        $this->assertSame('Nome Novo', $admin->refresh()->nome);

        // Trocando o e-mail: confirme que e voce, e nada e gravado.
        $this->post(route('perfil.atualizar'), ['nome' => 'Outro Nome', 'email' => 'trocado@teste.com'])
            ->assertRedirect(route('identidade.confirmar'));
        $this->assertSame('Nome Novo', $admin->refresh()->nome);
        $this->assertNotSame('trocado@teste.com', $admin->email);

        // Gestao de usuarios: listar segue; abrir o cadastro ja pede.
        $this->get(route('usuarios.index'))->assertOk();
        $this->get(route('usuarios.create'))->assertRedirect(route('identidade.confirmar'));
        $this->get(route('perfis-acesso.create'))->assertRedirect(route('identidade.confirmar'));
    }

    public function test_rotas_com_volume_respondem_com_o_guarda_bot_ligado(): void
    {
        // Um limite mal escrito so estoura na requisicao (o middleware valida os parametros).
        config([
            'guarda-bot.volume.modo' => 'observar',
            'guarda-bot.area_logada.modo' => 'observar',
            'guarda-bot.sinais_navegador.modo' => 'observar',
        ]);
        $this->criarRedeAutenticada();

        $this->get(route('clientes.index'))->assertOk();
        $this->getJson(route('clientes.buscar', ['q' => 'cl']))->assertOk();
        $this->get(route('usuarios.index'))->assertOk();
        $this->get(route('auditoria.exportar', ['de' => now()->toDateString(), 'ate' => now()->toDateString(), 'formato' => 'csv']))->assertOk();
    }
}
