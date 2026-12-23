<?php

declare(strict_types=1);

use App\Http\Controllers\SinoController;
use App\Modules\Agenda\Controllers\AgendaController;
use App\Modules\Auditoria\Controllers\AuditoriaController;
use App\Modules\Auth\Controllers\{DesafioDoisFatoresController, EsqueciSenhaController, LoginController, RedefinirSenhaController, RegistrarController, VerificacaoEmailController};
use App\Modules\Caixa\Controllers\CaixaController;
use App\Modules\Cliente\Controllers\{CarteiraController, ClienteController};
use App\Modules\Conta\Controllers\ContaController;
use App\Modules\Dashboard\Controllers\DashboardController;
use App\Modules\Despesa\Controllers\{CategoriaDespesaController, DespesaController};
use App\Modules\Estoque\Controllers\MovimentoEstoqueController;
use App\Modules\FormaPagamento\Controllers\FormaPagamentoController;
use App\Modules\Pagamento\Controllers\PagamentoController;
use App\Modules\PerfilAcesso\Controllers\PerfilAcessoController;
use App\Modules\Produto\Controllers\{CategoriaProdutoController, ProdutoArquivoController, ProdutoController};
use App\Modules\Seguranca\Controllers\{AutorizacaoDoComputadorController, ComputadoresController, ConfiguracoesDeSegurancaController, ConfirmacaoDeIdentidadeController, ConfirmacaoDoComputadorPorEmailController, ExigeDoisFatoresController, SuspensaoController, TrocaDeSenhaController};
use App\Modules\Seguranca\Support\LimitesDeVolume;
use App\Modules\Servico\Controllers\ServicoController;
use App\Modules\Tenant\Controllers\{AssinaturaController, EmpresaController};
use App\Modules\Usuario\Controllers\{DoisFatoresController, PerfilController, UsuarioController};
use App\Modules\Venda\Controllers\{AprovacoesDeDescontoController, PedidoDeDescontoController, VendaController};
use App\Support\IdDeRota;
use Illuminate\Support\Facades\Route;

// Pagina inicial: landing publica (usuario logado vai direto para o dashboard)
Route::get('/', fn () => auth()->check() ? redirect()->route('dashboard') : view('landing'))->name('home');

// Autenticacao (guest)
// Todo POST publico passa pelo GuardaBot (ADR-0024): `guarda-bot` pontua o risco
// (barato, local) ANTES de `guarda-bot.turnstile` gastar uma chamada de rede.
// Rota POST nova aqui precisa dele — o IntegracaoTest do GuardaBot confere.
Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('login', [LoginController::class, 'login'])->middleware(['throttle:login', 'guarda-bot', 'guarda-bot.turnstile']);
    Route::get('registrar', [RegistrarController::class, 'showRegistrationForm'])->name('registrar');
    Route::post('registrar', [RegistrarController::class, 'register'])->middleware(['throttle:5,1', 'guarda-bot', 'guarda-bot.turnstile']);

    // Segunda etapa do login (ADR-0022): a senha ja foi conferida, mas o usuario ainda NAO esta logado
    Route::get('login/dois-fatores', [DesafioDoisFatoresController::class, 'mostrar'])->name('login.dois-fatores');
    Route::post('login/dois-fatores', [DesafioDoisFatoresController::class, 'verificar'])->middleware(['throttle:dois-fatores', 'guarda-bot']);

    // Recuperacao de senha
    Route::get('esqueci-senha', [EsqueciSenhaController::class, 'showLinkRequestForm'])->name('senha.solicitar');
    Route::post('esqueci-senha', [EsqueciSenhaController::class, 'sendResetLinkEmail'])
        ->middleware(['throttle:5,1', 'guarda-bot', 'guarda-bot.turnstile'])
        ->name('senha.solicitar.enviar');
    Route::get('redefinir-senha/{token}', [RedefinirSenhaController::class, 'showResetForm'])->name('senha.redefinir.form');
    // Prefixo no throttle: sem ele o balde seria o mesmo do registro/recuperacao (mesma chave).
    Route::post('redefinir-senha', [RedefinirSenhaController::class, 'reset'])
        ->middleware(['throttle:5,1,redefinir-senha', 'guarda-bot'])
        ->name('senha.redefinir');
});

Route::post('logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

// Confirmacao de e-mail (ADR-0022): fora do `verified`, senao quem nao confirmou nunca chegaria aqui.
// Prefixo no throttle: sem ele a chave e so o usuario, e reenvio + link somavam no mesmo balde.
// `verificar.conta` derruba o suspenso/desativado tambem aqui; `verificacao.*` fica livre da
// confirmacao de identidade exigida por risco (sem laco).
Route::middleware(['auth', 'auth.session', 'verificar.conta'])->group(function () {
    Route::get('verificar-email', [VerificacaoEmailController::class, 'aviso'])->name('verificacao.aviso');
    Route::get('verificar-email/{id}/{hash}', [VerificacaoEmailController::class, 'verificar'])
        ->middleware(['signed', 'throttle:6,1,verificacao-link'])
        ->name('verificacao.verificar');
    Route::post('verificar-email/reenviar', [VerificacaoEmailController::class, 'reenviar'])
        ->middleware('throttle:6,1,verificacao-reenvio')
        ->name('verificacao.reenviar');
});

// Computador autorizado (ADR-0037): a tela de pedido fica FORA do `exigir.computador.autorizado`
// (e da troca de senha e do 2FA, que vem depois dele) — e para onde a barreira manda.
Route::middleware(['auth', 'auth.session', 'verificar.conta', 'verified:verificacao.aviso', 'verificar.rede'])->group(function () {
    Route::get('computador/autorizacao', [AutorizacaoDoComputadorController::class, 'mostrar'])->name('computador.autorizacao');
    Route::post('computador/autorizacao', [AutorizacaoDoComputadorController::class, 'pedir'])
        ->middleware('throttle:5,1,computador-pedir')
        ->name('computador.autorizacao.pedir');
    // A tela consulta a cada 5 s: 30 por minuto deixam folga para duas abas.
    Route::get('computador/autorizacao/situacao', [AutorizacaoDoComputadorController::class, 'situacao'])
        ->middleware('throttle:30,1,computador-situacao')
        ->name('computador.autorizacao.situacao');
    // Limites (1 por minuto, 5 links por hora) no controller/service, com aviso na tela.
    Route::post('computador/autorizacao/reenviar', [AutorizacaoDoComputadorController::class, 'reenviar'])
        ->middleware('throttle:10,1,computador-reenviar')
        ->name('computador.autorizacao.reenviar');
});

// Link do e-mail do Admin (ADR-0037): publico (o Admin pode abri-lo no celular, sem login),
// assinado e temporario (30 min), com token de uso unico. O GET so mostra a pagina com o botao —
// antivirus e pre-visualizacao de e-mail abrem links sozinhos; quem aprova e o POST. A assinatura
// e conferida no controller (link vencido ou adulterado recebe uma pagina clara, nao o 403 cru).
Route::middleware('throttle:10,1,computador-email')->group(function () {
    Route::get('computador/email/{autorizacao}', [ConfirmacaoDoComputadorPorEmailController::class, 'mostrar'])
        ->whereNumber('autorizacao')
        ->name('computador.email.mostrar');
    Route::post('computador/email/{autorizacao}', [ConfirmacaoDoComputadorPorEmailController::class, 'confirmar'])
        ->whereNumber('autorizacao')
        ->middleware('guarda-bot')
        ->name('computador.email.confirmar');
});

// Rotas autenticadas com verificacao de rede (e de e-mail confirmado)
// `auth.session`: sessao cai quando o hash da senha muda — e o que faz o logoutOtherDevices
// derrubar os outros aparelhos ao ligar o 2FA (e qualquer troca/redefinicao de senha).
// `exigir.computador.autorizado` primeiro: num computador nao aprovado nao se troca senha nem se
// configura 2FA. `exigir.troca.senha` antes do `exigir.2fa`: quem precisa trocar a senha troca
// primeiro (sem laco).
Route::middleware(['auth', 'auth.session', 'verificar.conta', 'verified:verificacao.aviso', 'verificar.rede', 'exigir.computador.autorizado', 'exigir.troca.senha', 'exigir.2fa'])->group(function () {

    // Meu Perfil — self-service (fora do verificar.empresa, perfil nao depende de empresa selecionada)
    // Trocar o e-mail (`:email` = so quando ele muda) pede "confirme que e voce".
    Route::get('perfil', [PerfilController::class, 'index'])->name('perfil.index');
    Route::post('perfil', [PerfilController::class, 'atualizar'])
        ->middleware('confirmar.identidade:email')->name('perfil.atualizar');
    // Trocar a propria senha pede so a senha atual (ADR-0038): sem "confirme que e voce". Confere a
    // senha, entao tem limite proprio (como a `senha/trocar`) e a senha atual nao e aparada.
    Route::post('perfil/senha', [PerfilController::class, 'atualizarSenha'])
        ->middleware('throttle:5,1,perfil-senha')
        ->name('perfil.senha');

    // 2FA self-service (aba Seguranca) — liberado pelo exigir.2fa via `perfil.*`
    // Acoes que conferem a senha tem limite proprio: sem ele, viram oraculo de forca bruta.
    // O 3o parametro do throttle (prefixo) separa os baldes — sem ele, a chave e so o
    // usuario e todas as rotas somam juntas (configurar com um erro ja dava 429).
    Route::post('perfil/dois-fatores', [DoisFatoresController::class, 'iniciar'])
        ->middleware('throttle:10,1,2fa-iniciar')
        ->name('perfil.dois-fatores.iniciar');
    Route::post('perfil/dois-fatores/confirmar', [DoisFatoresController::class, 'confirmar'])
        ->middleware('throttle:5,1,2fa-confirmar')
        ->name('perfil.dois-fatores.confirmar');
    Route::post('perfil/dois-fatores/codigos', [DoisFatoresController::class, 'regenerarCodigos'])
        ->middleware('throttle:5,1,2fa-codigos')
        ->name('perfil.dois-fatores.codigos');
    Route::delete('perfil/dois-fatores', [DoisFatoresController::class, 'desativar'])
        ->middleware('throttle:5,1,2fa-desativar')
        ->name('perfil.dois-fatores.desativar');

    // Confirmacao de identidade (GuardaBot fase B): fora do verificar.empresa e sem o middleware
    // confirmar.identidade — a propria tela nao pode exigir confirmacao (laco).
    Route::get('confirmar-identidade', [ConfirmacaoDeIdentidadeController::class, 'mostrar'])->name('identidade.confirmar');
    // A pagina pergunta antes de enviar o formulario se precisa confirmar (ADR-0038).
    Route::get('confirmar-identidade/situacao', [ConfirmacaoDeIdentidadeController::class, 'situacao'])
        ->middleware('throttle:30,1,identidade-situacao')
        ->name('identidade.situacao');
    Route::post('confirmar-identidade', [ConfirmacaoDeIdentidadeController::class, 'confirmar'])
        ->middleware('throttle:10,1,confirmar-identidade')
        ->name('identidade.confirmar.enviar');
    // Troca de senha obrigatoria (pedido do Admin ou prazo vencido) ou antecipada pela faixa de aviso.
    // Fora do verificar.empresa; a senha atual errada soma no contador da conta (5 = bloqueio).
    Route::get('senha/trocar', [TrocaDeSenhaController::class, 'mostrar'])->name('senha.trocar');
    Route::post('senha/trocar', [TrocaDeSenhaController::class, 'salvar'])
        ->middleware('throttle:5,1,trocar-senha')
        ->name('senha.trocar.salvar');
    // Para onde vai quem nao tem o 2FA numa acao em que a rede pede "so o codigo do app"
    // (`confirmar.identidade` com parte, `exportar.exige.2fa`; ADR-0038). Qualquer perfil, sem empresa.
    Route::get('seguranca/exige-2fa', [ExigeDoisFatoresController::class, 'mostrar'])
        ->name('seguranca.exige-2fa');

    // Rotas que necessitam empresa
    Route::middleware(['verificar.empresa', 'aplicar.contexto.empresa'])->group(function () {

        // GuardaBot nos dados sensiveis (fase B): `guarda-bot.sessao` avalia quem esta logado e
        // `guarda-bot.volume` conta o acesso por usuario. Limites em config/seguranca.php
        // (`volume`), lidos aqui ao registrar: com `route:cache`, mudar a variavel pede um
        // cache novo das rotas. Valor malformado cai no padrao (LimitesDeVolume) em vez de
        // derrubar toda requisicao do balde.
        $volumeClientes = LimitesDeVolume::middleware('clientes');
        $volumeExportacoes = LimitesDeVolume::middleware('exportacoes');
        $volumeUsuarios = LimitesDeVolume::middleware('usuarios');

        Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // O sino do cabecalho (computadores e descontos), consultado a cada 15 s por aba aberta.
        Route::get('sino', SinoController::class)->middleware(['sessao.leitura', 'throttle:30,1,sino'])->name('sino.pendencias');

        // Agenda
        Route::get('agenda', [AgendaController::class, 'index'])->name('agenda.index');
        Route::get('agenda/json', [AgendaController::class, 'json'])->name('agenda.json');
        Route::post('agenda/criar-rapido', [AgendaController::class, 'criarRapido'])->name('agenda.criar-rapido');
        Route::get('agenda/{agendamento}', [AgendaController::class, 'show'])->name('agenda.show');
        Route::get('agenda/{agendamento}/editar', [AgendaController::class, 'edit'])->name('agenda.edit');
        Route::put('agenda/{agendamento}', [AgendaController::class, 'update'])->name('agenda.update');
        Route::patch('agenda/{agendamento}/reagendar', [AgendaController::class, 'reagendar'])->name('agenda.reagendar');
        Route::patch('agenda/{agendamento}/confirmar', [AgendaController::class, 'confirmar'])->name('agenda.confirmar');
        Route::patch('agenda/{agendamento}/finalizar', [AgendaController::class, 'finalizar'])->name('agenda.finalizar');
        Route::patch('agenda/{agendamento}/cancelar', [AgendaController::class, 'cancelar'])->name('agenda.cancelar');

        // Vendas
        Route::get('vendas', [VendaController::class, 'index'])->name('vendas.index');
        Route::get('vendas/nova', [VendaController::class, 'create'])->name('vendas.create');
        Route::post('vendas', [VendaController::class, 'store'])->name('vendas.store');
        // Pedido de aprovacao de desconto (quem vende). Prefixo no throttle: sem ele o balde e um so
        // por pessoa, e a consulta de 5 em 5 s gastaria o limite de pedidos.
        Route::post('vendas/aprovacoes', [PedidoDeDescontoController::class, 'pedir'])->name('vendas.aprovacao.pedir')
            ->middleware('throttle:10,1,desconto-pedir');
        Route::get('vendas/aprovacoes/{aprovacao}/situacao', [PedidoDeDescontoController::class, 'situacao'])->name('vendas.aprovacao.situacao')
            ->middleware(['sessao.leitura', 'throttle:30,1,desconto-situacao'])->where('aprovacao', IdDeRota::PADRAO);
        Route::post('vendas/aprovacoes/{aprovacao}/cancelar', [PedidoDeDescontoController::class, 'cancelar'])->name('vendas.aprovacao.cancelar')
            ->middleware('throttle:20,1,desconto-cancelar')->where('aprovacao', IdDeRota::PADRAO);
        // O lado de quem aprova (`desconto.aprovar` ate o proprio limite, ou o Admin). O pedido e lido
        // sem o filtro de unidade da listagem: o sino pode chamar para outra unidade da pessoa.
        Route::prefix('aprovacoes-desconto')->name('aprovacoes-desconto.')->where(['aprovacao' => IdDeRota::PADRAO])->group(function () {
            Route::get('/', [AprovacoesDeDescontoController::class, 'index'])->name('index');
            Route::get('{aprovacao}', [AprovacoesDeDescontoController::class, 'show'])->name('show');
            Route::post('{aprovacao}/aprovar', [AprovacoesDeDescontoController::class, 'aprovar'])->name('aprovar')
                ->middleware('confirmar.identidade:descontos');
            Route::post('{aprovacao}/recusar', [AprovacoesDeDescontoController::class, 'recusar'])->name('recusar');
        });
        Route::patch('vendas/unico/{agendamento}/cancelar', [VendaController::class, 'cancelarUnico'])->name('vendas.cancelar-unico');
        Route::patch('vendas/etapas/{etapas}/cancelar', [VendaController::class, 'cancelarEtapas'])->name('vendas.cancelar-etapas');
        Route::patch('vendas/produto/{vendaProduto}/cancelar', [VendaController::class, 'cancelarProduto'])->name('vendas.cancelar-produto');
        // `{id}` cru (sem binding): o padrao barra texto antes do controller (`int $id`) e do banco.
        Route::get('vendas/recibo/{tipo}/{id}', [VendaController::class, 'recibo'])->name('vendas.recibo')
            ->whereIn('tipo', ['unico', 'etapas', 'produto'])->where('id', IdDeRota::PADRAO);
        Route::get('vendas/detalhes/{tipo}/{id}', [VendaController::class, 'show'])->name('vendas.show')
            ->whereIn('tipo', ['unico', 'etapas', 'produto'])->where('id', IdDeRota::PADRAO);
        Route::delete('vendas/unico/{agendamento}', [VendaController::class, 'excluirUnico'])->name('vendas.excluir-unico');
        Route::delete('vendas/etapas/{etapas}', [VendaController::class, 'excluirEtapas'])->name('vendas.excluir-etapas');
        Route::delete('vendas/produto/{vendaProduto}', [VendaController::class, 'excluirProduto'])->name('vendas.excluir-produto');

        // Clientes (dado pessoal: alvo de raspagem)
        Route::middleware(['guarda-bot.sessao', $volumeClientes])->group(function () {
            Route::get('clientes/buscar', [ClienteController::class, 'buscar'])->name('clientes.buscar');
            // Antes do resource: senao `clientes/{cliente}` engoliria "carteira".
            Route::get('clientes/carteira', [CarteiraController::class, 'index'])->name('clientes.carteira');
            Route::post('clientes/carteira/analisar', [CarteiraController::class, 'analisar'])
                ->middleware('throttle:10,1')
                ->name('clientes.carteira.analisar');
            Route::resource('clientes', ClienteController::class);
        });

        // Servicos
        Route::get('servicos/buscar', [ServicoController::class, 'buscar'])->name('servicos.buscar');
        Route::resource('servicos', ServicoController::class);

        // Financeiro (verificar plano)
        Route::middleware(['verificar.plano:financeiro'])->group(function () use ($volumeExportacoes) {
            // Contas a Receber
            Route::get('pagamentos', [PagamentoController::class, 'index'])->name('pagamentos.index');
            Route::get('pagamentos/{pagamento}/recibo', [PagamentoController::class, 'recibo'])->name('pagamentos.recibo');
            Route::get('contas-a-receber', [PagamentoController::class, 'contasAReceber'])->name('pagamentos.contas-a-receber');

            // Parcelas de contas a receber
            Route::get('parcelas-pagamento/{parcela}/baixa', [PagamentoController::class, 'baixaParcelaForm'])->name('parcelas-pagamento.baixa-form');
            Route::post('parcelas-pagamento/{parcela}/baixa', [PagamentoController::class, 'baixaParcela'])->name('parcelas-pagamento.baixa');
            Route::patch('parcelas-pagamento/{parcela}/renegociar', [PagamentoController::class, 'renegociarParcela'])->name('parcelas-pagamento.renegociar');
            Route::patch('parcelas-pagamento/{parcela}/cancelar', [PagamentoController::class, 'cancelarParcela'])->name('parcelas-pagamento.cancelar');

            // Contas a Pagar
            Route::get('contas-a-pagar', [DespesaController::class, 'contasAPagar'])->name('despesas.contas-a-pagar');
            Route::get('despesas/{despesa}/recibo', [DespesaController::class, 'recibo'])->name('despesas.recibo');
            Route::patch('despesas/{despesa}/cancelar', [DespesaController::class, 'cancelar'])->name('despesas.cancelar');
            Route::resource('despesas', DespesaController::class)->except(['show', 'edit', 'update']);
            Route::resource('categorias-despesa', CategoriaDespesaController::class)->except(['show']);

            // Parcelas de contas a pagar
            Route::get('parcelas-despesa/{parcela}/baixa', [DespesaController::class, 'baixaParcelaForm'])->name('parcelas-despesa.baixa-form');
            Route::post('parcelas-despesa/{parcela}/baixa', [DespesaController::class, 'baixaParcela'])->name('parcelas-despesa.baixa');
            Route::patch('parcelas-despesa/{parcela}/cancelar', [DespesaController::class, 'cancelarParcela'])->name('parcelas-despesa.cancelar');

            // Formas de Pagamento (configuração)
            Route::resource('formas-pagamento', FormaPagamentoController::class)->except(['show']);

            // Contas financeiras (caixa, banco, carteira)
            Route::get('contas/{conta}/extrato', [ContaController::class, 'extrato'])->name('contas.extrato');
            // Exportar e baixar o extrato: a parte "Exportacoes" da confirmacao (se a rede marcou,
            // ADR-0038) + GuardaBot. O status fica de fora: a tela consulta a cada 4 s enquanto
            // processa, e contar isso estouraria o balde. Baixar e download (`voltar`): confirmado,
            // a pessoa volta ao extrato e repete. `exportar.exige.2fa` (antes): "so o codigo" e o
            // modo "um codigo a cada arquivo".
            Route::post('contas/{conta}/exportar', [ContaController::class, 'exportar'])
                ->middleware(['exportar.exige.2fa', 'confirmar.identidade:exportacoes', 'guarda-bot.sessao', $volumeExportacoes])
                ->name('contas.exportar');
            Route::get('contas/{conta}/exportacoes/status', [ContaController::class, 'exportacoesStatus'])->name('contas.exportacoes.status');
            Route::get('contas/{conta}/exportacoes/{exportacao}/baixar', [ContaController::class, 'baixarExportacao'])
                ->middleware(['exportar.exige.2fa', 'confirmar.identidade:exportacoes,voltar', 'guarda-bot.sessao', $volumeExportacoes])
                ->name('contas.exportacoes.baixar');
            Route::delete('contas/{conta}/exportacoes/{exportacao}', [ContaController::class, 'excluirExportacao'])->name('contas.exportacoes.excluir');
            Route::patch('contas/{conta}/inativar', [ContaController::class, 'inativar'])->name('contas.inativar');
            Route::patch('contas/{conta}/reativar', [ContaController::class, 'reativar'])->name('contas.reativar');
            Route::resource('contas', ContaController::class)->except(['show']);

            // Caixa
            Route::get('caixas', [CaixaController::class, 'index'])->name('caixas.index');
            Route::post('caixas', [CaixaController::class, 'store'])->name('caixas.store');
            // Recebimentos por periodo — ANTES de caixas/{caixa} (senao o wildcard captura "recebimentos").
            Route::get('caixas/recebimentos', [CaixaController::class, 'recebimentos'])->name('caixas.recebimentos');
            Route::get('caixas/{caixa}', [CaixaController::class, 'show'])->name('caixas.show');
            Route::patch('caixas/{caixa}/fechar', [CaixaController::class, 'fechar'])->name('caixas.fechar');
            Route::patch('caixas/{caixa}/reabrir', [CaixaController::class, 'reabrir'])->name('caixas.reabrir');
            Route::post('caixas/{caixa}/sangria', [CaixaController::class, 'sangria'])->name('caixas.sangria');
            Route::post('caixas/{caixa}/reforco', [CaixaController::class, 'reforco'])->name('caixas.reforco');
        });

        // Produtos (cadastro independente)
        Route::get('produtos/buscar', [ProdutoController::class, 'buscar'])->name('produtos.buscar');

        // Galeria de imagens do produto (AJAX). Rascunho antes do resource para
        // 'arquivos' nao ser capturado como {produto}.
        Route::post('produtos/arquivos/rascunho', [ProdutoArquivoController::class, 'storeRascunho'])->name('produtos.arquivos.rascunho.store');
        Route::delete('produtos/arquivos/rascunho', [ProdutoArquivoController::class, 'destroyRascunho'])->name('produtos.arquivos.rascunho.destroy');
        Route::post('produtos/{produto}/arquivos', [ProdutoArquivoController::class, 'store'])->name('produtos.arquivos.store');
        Route::patch('produtos/{produto}/arquivos/reordenar', [ProdutoArquivoController::class, 'reordenar'])->name('produtos.arquivos.reordenar');
        Route::patch('produtos/{produto}/arquivos/{arquivo}/principal', [ProdutoArquivoController::class, 'principal'])->name('produtos.arquivos.principal');
        Route::delete('produtos/{produto}/arquivos/{arquivo}', [ProdutoArquivoController::class, 'destroy'])->name('produtos.arquivos.destroy');

        Route::resource('produtos', ProdutoController::class);
        Route::resource('categorias-produto', CategoriaProdutoController::class)->except(['show']);

        // Estoque - movimentação (verificar plano)
        Route::middleware(['verificar.plano:estoque'])->group(function () {
            Route::resource('movimentos-estoque', MovimentoEstoqueController::class)->only(['index', 'create', 'store']);
        });

        // Administracao
        // Contratar/cancelar unidade e ato comercial do operador (painel de superusuario,
        // futuro; hoje `php artisan empresa:contratar`). O tenant so consulta e edita cadastro.
        Route::resource('empresas', EmpresaController::class)->only(['index', 'edit', 'update']);
        // Gestao de usuarios e perfis: "confirme que e voce" so ao gravar, e so nas partes que a rede
        // marcou (ADR-0038; `usuarios` vira "Contas de Admin" quando o alvo e ou passa a ser Admin).
        // Abrir o cadastro nunca pede. Listar e abrir usuario contam volume.
        Route::post('usuarios/{usuario}/redefinir-2fa', [DoisFatoresController::class, 'redefinir'])
            ->middleware('confirmar.identidade:usuarios')->name('usuarios.redefinir-2fa');
        Route::post('usuarios/{usuario}/reativar', [SuspensaoController::class, 'reativar'])
            ->middleware('confirmar.identidade:usuarios')->name('usuarios.reativar');
        // Interruptor ativo/inativo da lista (ADR-0038). "Reativar" acima e a conta SUSPENSA.
        Route::patch('usuarios/{usuario}/ativo', [UsuarioController::class, 'ativo'])
            ->middleware('confirmar.identidade:usuarios')->name('usuarios.ativo');
        Route::resource('usuarios', UsuarioController::class)->except(['show'])
            ->middlewareFor(['index', 'edit'], $volumeUsuarios)
            ->middlewareFor(['store', 'update', 'destroy'], 'confirmar.identidade:usuarios');
        Route::resource('perfis-acesso', PerfilAcessoController::class)->parameters(['perfis-acesso' => 'perfil_acesso'])
            ->middlewareFor(['store', 'update', 'destroy'], 'confirmar.identidade:perfis');
        // Seguranca > Configuracoes (so o Admin da rede). Cada mudanca pede o codigo do app no
        // proprio PATCH — por isso SEM `confirmar.identidade`, que pediria o codigo duas vezes.
        // 5 tentativas por minuto por pessoa, num balde proprio.
        Route::get('seguranca/configuracoes', [ConfiguracoesDeSegurancaController::class, 'index'])
            ->name('seguranca.configuracoes');
        Route::patch('seguranca/configuracoes/{chave}', [ConfiguracoesDeSegurancaController::class, 'alterar'])
            ->where('chave', '[a-z0-9_]+')
            ->middleware('throttle:5,1,configuracoes-seguranca')
            ->name('seguranca.configuracoes.alterar');
        Route::patch('seguranca/configuracoes/{chave}/modo', [ConfiguracoesDeSegurancaController::class, 'alterarModo'])
            ->where('chave', '[a-z0-9_]+')
            ->middleware('throttle:5,1,configuracoes-seguranca')
            ->name('seguranca.configuracoes.modo');
        // As escolhas da Confirmacao de identidade (ADR-0038): ligar e acertar as quatro passaria das 5
        // por minuto do balde acima; o codigo errado continua contando no bloqueio da conta (5 erros).
        Route::patch('seguranca/configuracoes/{chave}/ajustes/{ajuste}', [ConfiguracoesDeSegurancaController::class, 'alterarAjuste'])
            ->where(['chave' => '[a-z0-9_]+', 'ajuste' => '[a-z_]+'])
            ->middleware('throttle:10,1,configuracoes-ajustes')
            ->name('seguranca.configuracoes.ajuste');
        // Seguranca > Computadores (ADR-0037): pedidos, autorizados e encerrados — so o Admin da rede.
        Route::get('seguranca/computadores', [ComputadoresController::class, 'index'])->name('seguranca.computadores');
        // Aprovar e dar acesso: "confirme que e voce" sempre (ADR-0038: com o item ligado, no metodo
        // e na validade dele). Recusar e revogar tiram acesso.
        Route::post('seguranca/computadores/{autorizacao}/aprovar', [ComputadoresController::class, 'aprovar'])
            ->whereNumber('autorizacao')
            ->middleware('confirmar.identidade:computador')
            ->name('seguranca.computadores.aprovar');
        Route::post('seguranca/computadores/{autorizacao}/recusar', [ComputadoresController::class, 'recusar'])
            ->whereNumber('autorizacao')
            ->name('seguranca.computadores.recusar');
        Route::post('seguranca/computadores/{autorizacao}/revogar', [ComputadoresController::class, 'revogar'])
            ->whereNumber('autorizacao')
            ->name('seguranca.computadores.revogar');
        // O Admin pede a troca de senha a toda a equipe (agora ou amanha): o mesmo codigo e o mesmo balde.
        Route::post('seguranca/configuracoes/troca-de-senha', [ConfiguracoesDeSegurancaController::class, 'pedirTrocaDeSenha'])
            ->middleware('throttle:5,1,configuracoes-seguranca')
            ->name('seguranca.configuracoes.troca-senha');
        Route::get('minha-assinatura', [AssinaturaController::class, 'index'])->name('assinatura.index');
        Route::post('minha-assinatura/transicionar', [AssinaturaController::class, 'transicionar'])->name('assinatura.transicionar');
        Route::post('minha-assinatura/renovar-teste', [AssinaturaController::class, 'renovarTeste'])->name('assinatura.renovar-teste');
        // Auditoria: so leitura (a trilha e imutavel — nao ha rota de editar ou excluir).
        Route::get('auditoria', [AuditoriaController::class, 'index'])->name('auditoria.index');
        // Gerar o arquivo custa (planilha de ate 20 000 linhas, PDF do dia): um balde por pessoa
        // para as duas rotas — 10 por minuto, planilha e PDF somados. Levar a trilha da rede
        // inteira e exportacao: a parte "Exportacoes" da confirmacao + o mesmo volume do extrato.
        // Sao downloads (`voltar`): confirmado, a pessoa volta a tela da auditoria e repete. Antes
        // da confirmacao, `exportar.exige.2fa` ("so o codigo" e "um codigo a cada arquivo").
        Route::get('auditoria/exportar', [AuditoriaController::class, 'exportar'])
            ->middleware(['throttle:10,1,auditoria-exportar', 'exportar.exige.2fa', 'confirmar.identidade:exportacoes,voltar', $volumeExportacoes])
            ->name('auditoria.exportar');
        Route::get('auditoria/pdf', [AuditoriaController::class, 'pdf'])
            ->middleware(['throttle:10,1,auditoria-exportar', 'exportar.exige.2fa', 'confirmar.identidade:exportacoes,voltar', $volumeExportacoes])
            ->name('auditoria.pdf');
    });
});
