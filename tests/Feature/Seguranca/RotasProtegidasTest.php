<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Enums\{FormatoExportacao, StatusExportacao};
use App\Modules\Conta\Models\{Conta, Exportacao};
use App\Modules\Seguranca\Enums\ParteDaConfirmacao;
use App\Modules\Seguranca\Services\ConfirmacaoDeIdentidade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Route, Storage};
use Tests\Concerns\LigaConfirmacao;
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
    use LigaConfirmacao, RefreshDatabase;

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
     * "Hoje" da auditoria: o do fuso de Sao Paulo, nao o do app (UTC). Das 21h as 24h locais o UTC
     * ja virou o dia, e a auditoria recusa o dia que ainda nao chegou.
     */
    private function hojeNaAuditoria(): string
    {
        return now((string) config('auditoria.fuso'))->toDateString();
    }

    /**
     * 22h30 em Sao Paulo (o UTC ja e o dia seguinte): o teste que pede o arquivo de hoje cobre a
     * virada do dia a qualquer hora em que a suite rodar, e nao so depois das 21h.
     */
    private function irParaAs22h30EmSaoPaulo(): void
    {
        $this->travelTo(now((string) config('auditoria.fuso'))->setTime(22, 30)->utc());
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
        // `exportar.exige.2fa` antes da confirmacao da parte Exportacoes ("so o codigo" e "um codigo
        // a cada arquivo"; comportamento no ExportacaoExigeDoisFatoresTest e ConfirmacaoPorParteTest).
        $this->assertMiddlewaresEmOrdem(
            ['contas.exportar'],
            ['verificar.plano:financeiro', 'exportar.exige.2fa', 'confirmar.identidade:exportacoes', 'guarda-bot.sessao', self::VOLUME_EXPORTACOES],
        );

        // Downloads (GET que devolve anexo): `:voltar` — depois de confirmar, a pessoa volta para
        // a pagina de onde clicou, nunca para a URL do arquivo.
        $this->assertMiddlewaresEmOrdem(
            ['contas.exportacoes.baixar'],
            ['verificar.plano:financeiro', 'exportar.exige.2fa', 'confirmar.identidade:exportacoes,voltar', 'guarda-bot.sessao', self::VOLUME_EXPORTACOES],
        );

        $this->assertMiddlewaresEmOrdem(
            ['auditoria.exportar', 'auditoria.pdf'],
            ['exportar.exige.2fa', 'confirmar.identidade:exportacoes,voltar', self::VOLUME_EXPORTACOES],
        );

        // A barreira e so das exportacoes: consultar o status ou o extrato nao passa por ela.
        $this->assertSemMiddleware(['contas.exportacoes.status', 'contas.extrato', 'auditoria.index'], 'exportar.exige.2fa');
        $this->assertSemMiddleware(['contas.exportacoes.baixar', 'auditoria.exportar', 'auditoria.pdf'], 'confirmar.identidade');

        // O balde proprio da geracao do arquivo continua.
        foreach (['auditoria.exportar', 'auditoria.pdf'] as $rota) {
            $this->assertContains('throttle:10,1,auditoria-exportar', $this->middlewares($rota));
        }

        // O status e consultado pela tela a cada 4 s enquanto ha exportacao processando: contar
        // volume ali estouraria o balde de quem so esta esperando o arquivo.
        $this->assertSemMiddleware(['contas.exportacoes.status', 'contas.extrato'], self::VOLUME_EXPORTACOES);
    }

    /** Nenhum `confirmar.identidade`, com ou sem parametro. */
    private function assertSemConfirmacao(array $rotas): void
    {
        foreach ($rotas as $rota) {
            $confirmacoes = array_filter($this->middlewares($rota), fn ($m) => is_string($m) && str_starts_with($m, 'confirmar.identidade'));
            $this->assertSame([], array_values($confirmacoes), "{$rota} nao deveria pedir confirmacao.");
        }
    }

    public function test_acoes_criticas_pedem_confirmacao_pela_parte(): void
    {
        // Gravar pede pela parte (a rede escolhe se pede, ADR-0038); abrir o cadastro nunca pede.
        $this->assertMiddlewaresEmOrdem([
            'usuarios.store', 'usuarios.update', 'usuarios.destroy', 'usuarios.redefinir-2fa', 'usuarios.reativar',
        ], ['confirmar.identidade:usuarios']);
        $this->assertMiddlewaresEmOrdem(['perfis-acesso.store', 'perfis-acesso.update', 'perfis-acesso.destroy'], ['confirmar.identidade:perfis']);
        $this->assertMiddlewaresEmOrdem(['aprovacoes-desconto.aprovar'], ['confirmar.identidade:descontos']);
        $this->assertSemConfirmacao(['usuarios.create', 'usuarios.edit', 'perfis-acesso.create', 'perfis-acesso.edit']);

        // Recusar desconto nao autoriza nada, e o vendedor nao confirma para pedir nem para vender.
        $this->assertSemConfirmacao([
            'aprovacoes-desconto.index', 'aprovacoes-desconto.show', 'aprovacoes-desconto.recusar',
            'vendas.aprovacao.pedir', 'vendas.aprovacao.situacao', 'vendas.aprovacao.cancelar', 'vendas.store', 'sino.pendencias',
        ]);

        // As excecoes sempre ligadas por rota: trocar o e-mail e aprovar computador.
        $this->assertMiddlewaresEmOrdem(['perfil.atualizar'], ['confirmar.identidade:email']);
        $this->assertMiddlewaresEmOrdem(['seguranca.computadores.aprovar'], ['confirmar.identidade:computador']);

        // Listar e abrir usuario contam volume.
        $this->assertMiddlewaresEmOrdem(['usuarios.index', 'usuarios.edit'], [self::VOLUME_USUARIOS]);

        // Consultar nao pede; trocar a propria senha pede so a senha atual; desligar o 2FA e gerar
        // codigos novos conferem o codigo na propria acao.
        $this->assertSemConfirmacao([
            'usuarios.index', 'perfis-acesso.index', 'perfis-acesso.show', 'perfil.index', 'perfil.senha',
            'perfil.dois-fatores.desativar', 'perfil.dois-fatores.codigos',
        ]);

        // Sem laco: a propria tela, a explicacao do 2FA, o logout e a verificacao de e-mail nunca pedem.
        $this->assertSemConfirmacao([
            'identidade.confirmar', 'identidade.confirmar.enviar', 'seguranca.exige-2fa', 'logout',
            'verificacao.aviso', 'verificacao.verificar', 'verificacao.reenviar',
        ]);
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

        // Gestao de usuarios com o item desligado (padrao): listar, abrir e gravar seguem sem pedir.
        $this->get(route('usuarios.index'))->assertOk();
        $this->get(route('usuarios.create'))->assertOk();
        $this->get(route('perfis-acesso.create'))->assertOk();
        $this->post(route('perfis-acesso.store'), ['name' => 'Caixa'])->assertRedirect(route('perfis-acesso.index'));

        // Com a parte marcada: abrir segue, gravar pede.
        $this->ligarConfirmacao($admin->rede, [ParteDaConfirmacao::PerfisDeAcesso]);
        $admin->unsetRelation('rede');
        $this->get(route('perfis-acesso.create'))->assertOk();
        $this->post(route('perfis-acesso.store'), ['name' => 'Estoque'])->assertRedirect(route('identidade.confirmar'));
    }

    public function test_download_da_auditoria_confirmado_volta_para_a_pagina_de_onde_clicou(): void
    {
        $this->irParaAs22h30EmSaoPaulo();
        $this->ligarConfirmacao($this->criarRedeAutenticada()['rede'], [ParteDaConfirmacao::Exportacoes]);
        $hoje = $this->hojeNaAuditoria();

        foreach ([
            route('auditoria.exportar', ['de' => $hoje, 'ate' => $hoje, 'formato' => 'csv']),
            route('auditoria.pdf', ['dia' => $hoje]),
        ] as $download) {
            $this->from(route('auditoria.index'))->get($download)->assertRedirect(route('identidade.confirmar'));

            // Volta para a tela com "repita", nao para a URL do arquivo (que baixaria e deixaria a
            // tela de confirmacao parada).
            $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
                ->assertRedirect(route('auditoria.index'))
                ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.');

            // Repetindo, dentro da janela da confirmacao, o arquivo sai.
            $this->get($download)->assertOk()->assertDownload();

            session()->forget(ConfirmacaoDeIdentidade::CHAVE_CONFIRMADA_EM);
        }
    }

    public function test_download_do_extrato_confirmado_volta_para_o_extrato(): void
    {
        Storage::fake('r2');
        $ctx = $this->criarRedeAutenticada();
        $this->ligarConfirmacao($ctx['rede'], [ParteDaConfirmacao::Exportacoes]);
        $conta = Conta::where('empresa_id', $ctx['empresa']->id)->where('eh_caixa_padrao', true)->firstOrFail();
        Storage::disk('r2')->put('exportacoes/teste.csv', "Data;Tipo\n");
        $exportacao = Exportacao::create([
            'rede_id' => $ctx['rede']->id,
            'empresa_id' => $ctx['empresa']->id,
            'conta_id' => $conta->id,
            'usuario_id' => $ctx['usuario']->id,
            'formato' => FormatoExportacao::Csv,
            'periodo_inicio' => '2026-07-01',
            'periodo_fim' => '2026-07-31',
            'status' => StatusExportacao::Pronto,
            'disco' => 'r2',
            'caminho' => 'exportacoes/teste.csv',
            'nome_arquivo' => 'extrato.csv',
        ]);
        $baixar = route('contas.exportacoes.baixar', ['conta' => $conta, 'exportacao' => $exportacao]);

        $this->from(route('contas.extrato', $conta))->get($baixar)->assertRedirect(route('identidade.confirmar'));

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertRedirect(route('contas.extrato', $conta))
            ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.');

        $this->get($baixar)->assertOk()->assertDownload('extrato.csv');
    }

    public function test_download_com_confirmacao_exigida_por_risco_tambem_volta_para_a_pagina(): void
    {
        // A marca e da rota: o `verificar.conta` (risco) pede a confirmacao antes do middleware
        // da rota, e o destino continua sendo a pagina, nao o arquivo.
        config(['guarda-bot.area_logada.modo' => 'ativo']);
        $this->criarRedeAutenticada();
        session([ConfirmacaoDeIdentidade::CHAVE_EXIGIDA => true]);

        $this->from(route('auditoria.index'))
            ->get(route('auditoria.pdf', ['dia' => $this->hojeNaAuditoria()]))
            ->assertRedirect(route('identidade.confirmar'));

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertRedirect(route('auditoria.index'))
            ->assertSessionHas('sucesso', 'Identidade confirmada. Repita a ação.');
    }

    public function test_download_sem_pagina_anterior_confirma_e_vai_para_o_painel(): void
    {
        $this->ligarConfirmacao($this->criarRedeAutenticada()['rede'], [ParteDaConfirmacao::Exportacoes]);
        // Parametros em ordem alfabetica: e assim que a sessao guarda a ultima URL (fullUrl).
        $download = route('auditoria.pdf', ['dia' => $this->hojeNaAuditoria()]);

        // Sem Referer e com a ultima tela sendo o proprio arquivo (ex.: baixou antes, a janela venceu).
        $this->withSession(['_previous' => ['url' => $download]])
            ->get($download)
            ->assertRedirect(route('identidade.confirmar'));

        $this->post(route('identidade.confirmar.enviar'), ['valor' => 'password'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('sucesso');
    }

    public function test_rotas_com_volume_respondem_com_o_guarda_bot_ligado(): void
    {
        // Um limite mal escrito so estoura na requisicao (o middleware valida os parametros).
        config([
            'guarda-bot.volume.modo' => 'observar',
            'guarda-bot.area_logada.modo' => 'observar',
            'guarda-bot.sinais_navegador.modo' => 'observar',
        ]);
        $this->irParaAs22h30EmSaoPaulo();
        $this->criarRedeAutenticada();
        $hoje = $this->hojeNaAuditoria();

        $this->get(route('clientes.index'))->assertOk();
        $this->getJson(route('clientes.buscar', ['q' => 'cl']))->assertOk();
        $this->get(route('usuarios.index'))->assertOk();
        $this->get(route('auditoria.exportar', ['de' => $hoje, 'ate' => $hoje, 'formato' => 'csv']))->assertOk();
    }
}
