<?php

declare(strict_types=1);

use App\Exceptions\{ConflitoAgendamentoException, EmpresaNaoEncontradaException, NegocioException, PlanoLimiteException, TenantNaoEncontradoException};
use App\Http\Middleware\{AgruparAtividadesDaRequisicao, AplicarContextoEmpresa, AutenticarCron, CabecalhosSeguranca, ConfirmarIdentidade, ExigirComputadorAutorizado, ExigirDoisFatores, ExigirDoisFatoresParaExportar, ExigirTrocaDeSenha, IdentificarRequisicao, SessaoSomenteLeitura, VerificarCsrf, VerificarEmpresa, VerificarPlano, VerificarRede, VerificarSituacaoDaConta};
use App\Modules\Arquivo\Console\LimparRascunhosArquivo;
use App\Modules\Auth\Console\RedefinirDoisFatores;
use App\Modules\Conta\Console\LimparExportacoes;
use App\Modules\Ia\Console\TestarIa;
use App\Modules\Seguranca\Console\DesligarComputadorAutorizado;
use App\Modules\Tenant\Console\ExpirarTrial;
use App\Support\Banco\Console\ImportarSqlite;
use App\Support\CamposSecretos;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\{Exceptions, Middleware};
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\{PermissionMiddleware, RoleMiddleware};
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Fora de qualquer grupo: o agendador HTTP nao usa sessao/CSRF/tenant.
        then: function (): void {
            Route::group([], __DIR__.'/../routes/cron.php');
        },
    )
    ->withCommands([
        LimparRascunhosArquivo::class,
        LimparExportacoes::class,
        ExpirarTrial::class,
        TestarIa::class,
        RedefinirDoisFatores::class,
        DesligarComputadorAutorizado::class,
        ImportarSqlite::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Railway (e afins) terminam o TLS no proxy e encaminham via HTTP.
        // Confiar no proxy faz o Laravel enxergar o esquema HTTPS correto (assets, cookies, redirects).
        $middleware->trustProxies(at: '*');

        // Cabecalhos de seguranca + CSP com nonce (ADR-0023). `prepend` = o mais externo
        // de todos: ate o 400 de uma URL malformada (ValidatePathEncoding) sai com eles.
        $middleware->prepend(CabecalhosSeguranca::class);

        // Id da requisicao no Context e no X-Request-Id. Prepend depois = ainda mais externo.
        $middleware->prepend(IdentificarRequisicao::class);

        // CSRF sem o cookie XSRF-TOKEN (legivel por JS e sem uso aqui) — ver VerificarCsrf.
        $middleware->web(replace: [PreventRequestForgery::class => VerificarCsrf::class]);

        // A confirmacao de identidade compara a senha como foi digitada: cadastro, perfil e login
        // nao aparam a senha (`password` e afins ja ficam de fora), entao o campo da tela tambem
        // nao. O middleware e global e roda antes do roteamento: o caminho identifica a rota.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->isMethod('POST') && $request->is('confirmar-identidade', 'senha/trocar', 'perfil/senha'),
        ]);

        // Uma operacao = um lote na trilha de auditoria (so requests de escrita).
        $middleware->web(append: [AgruparAtividadesDaRequisicao::class]);

        // Quem grava a sessao e o StartSession: a consulta de fundo que so le precisa envolve-lo.
        $middleware->prependToPriorityList(before: StartSession::class, prepend: SessaoSomenteLeitura::class);

        $middleware->alias([
            'cron.auth' => AutenticarCron::class,
            'verificar.conta' => VerificarSituacaoDaConta::class,
            'verificar.rede' => VerificarRede::class,
            'exigir.2fa' => ExigirDoisFatores::class,
            'exigir.troca.senha' => ExigirTrocaDeSenha::class,
            'exigir.computador.autorizado' => ExigirComputadorAutorizado::class,
            'confirmar.identidade' => ConfirmarIdentidade::class,
            'exportar.exige.2fa' => ExigirDoisFatoresParaExportar::class,
            'verificar.empresa' => VerificarEmpresa::class,
            'aplicar.contexto.empresa' => AplicarContextoEmpresa::class,
            'verificar.plano' => VerificarPlano::class,
            'sessao.leitura' => SessaoSomenteLeitura::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Segredos nunca voltam no withInput() da validacao: a sessao fica no banco e o campo nem usa
        // old(). Lista unica com o `TratamentoErros` (o padrao do Laravel e somado, sem repetir).
        $exceptions->dontFlash(CamposSecretos::CAMPOS);

        // Registro nao encontrado em pedido JSON: o Laravel ecoaria "No query results for model
        // [App\...] 123". Responde so "Pagina nao encontrada", como a pagina HTML.
        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson() && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => __('Not Found')], 404);
            }
        });

        $exceptions->renderable(function (PlanoLimiteException $e) {
            return redirect()->route('dashboard')
                ->with('erro', $e->getMessage());
        });

        $exceptions->renderable(function (TenantNaoEncontradoException $e) {
            return redirect()->route('login')
                ->withErrors(['rede' => $e->getMessage()]);
        });

        $exceptions->renderable(function (EmpresaNaoEncontradaException $e) {
            return redirect()->route('dashboard')
                ->with('erro', $e->getMessage());
        });

        $exceptions->renderable(function (ConflitoAgendamentoException $e) {
            return back()
                ->with('erro', $e->getMessage())
                ->withInput();
        });

        $exceptions->renderable(function (NegocioException $e) {
            return back()
                ->with('erro', $e->getMessage())
                ->withInput();
        });
    })->create();
