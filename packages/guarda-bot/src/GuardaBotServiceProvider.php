<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Ricardo07g\GuardaBot\Console\{DiagnosticarGuardaBot, InstalarGuardaBot};
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\Http\Controllers\ScriptDosSinais;
use Ricardo07g\GuardaBot\Http\Middleware\{AvaliarSessao, LimitarVolume, ProtegerContraBots, VerificarTurnstile};
use Ricardo07g\GuardaBot\Respostas\RespostaPadrao;

/**
 * Registra o GuardaBot na aplicacao (auto-discovery via composer.json).
 *
 * - Config `guarda-bot` (publicavel com a tag `guarda-bot-config`).
 * - Views no namespace `guarda-bot`: <x-guarda-bot::protecao />,
 *   <x-guarda-bot::armadilha />, <x-guarda-bot::sinais /> e
 *   <x-guarda-bot::turnstile />.
 * - Rota `guarda-bot.sinais` (GET), que serve o script dos sinais do
 *   navegador fora do grupo `web`: sem sessao nem cookie.
 * - Middlewares `guarda-bot` (pontuacao de risco), `guarda-bot.turnstile`
 *   (desafio), `guarda-bot.volume` (limite de acesso a dados sensiveis) e
 *   `guarda-bot.sessao` (risco da sessao na area logada).
 *   Prefixados para nao colidir com aliases da aplicacao.
 * - Comandos `guarda-bot:instalar` e `guarda-bot:diagnosticar`.
 */
class GuardaBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/guarda-bot.php', 'guarda-bot');

        $this->app->singleton(AvaliadorDeRisco::class);
        $this->app->singleton(Carimbo::class);
        $this->app->singleton(RiscoDaSessao::class);
        // A aplicacao troca este binding para responder a `ExigirVerificacao`.
        $this->app->bindIf(RespostaADecisao::class, RespostaPadrao::class);
    }

    public function boot(Router $router): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'guarda-bot');

        $router->aliasMiddleware('guarda-bot', ProtegerContraBots::class);
        $router->aliasMiddleware('guarda-bot.turnstile', VerificarTurnstile::class);
        $router->aliasMiddleware('guarda-bot.volume', LimitarVolume::class);
        $router->aliasMiddleware('guarda-bot.sessao', AvaliarSessao::class);

        // Com as rotas em cache, esta ja esta dentro do cache.
        if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $router->get((string) config('guarda-bot.sinais_navegador.rota'), ScriptDosSinais::class)
                ->name('guarda-bot.sinais');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/guarda-bot.php' => config_path('guarda-bot.php'),
            ], 'guarda-bot-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/guarda-bot'),
            ], 'guarda-bot-views');

            $this->commands([
                InstalarGuardaBot::class,
                DiagnosticarGuardaBot::class,
            ]);
        }
    }
}
