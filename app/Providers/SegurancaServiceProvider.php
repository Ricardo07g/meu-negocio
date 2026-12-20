<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Seguranca\Eventos\ConfirmacaoDeIdentidadeEstourada;
use App\Modules\Seguranca\Listeners\ResponderAAutomacao;
use App\Modules\Seguranca\Services\{BloqueioDeConta, RespostaDoApp};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\{Event, Gate};
use Illuminate\Support\ServiceProvider;
use Ricardo07g\GuardaBot\Contratos\RespostaADecisao;
use Ricardo07g\GuardaBot\Eventos\{AutomacaoSuspeita, RequisicaoRecusada, VerificacaoExigida, VolumeExcedido};

/**
 * Politica de seguranca do app sobre o GuardaBot (parte 2, fase B): a resposta as
 * decisoes do pacote, os ouvintes dos eventos, o canal de log dos vereditos e o gate da
 * reativacao de conta.
 */
class SegurancaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // O pacote liga a resposta padrao com `bindIf`; este bind vence em qualquer ordem.
        $this->app->bind(RespostaADecisao::class, RespostaDoApp::class);
    }

    public function boot(): void
    {
        // Vereditos do pacote no canal `seguranca` sem variavel nova em producao; um
        // GUARDA_BOT_LOG_CANAL informado continua valendo.
        if (blank(config('guarda-bot.log_canal'))) {
            config(['guarda-bot.log_canal' => config('seguranca.log_canal')]);
        }

        Event::listen(AutomacaoSuspeita::class, [ResponderAAutomacao::class, 'aoDetectar']);
        Event::listen(ConfirmacaoDeIdentidadeEstourada::class, [ResponderAAutomacao::class, 'aoEstourarConfirmacao']);
        Event::listen(VolumeExcedido::class, [ResponderAAutomacao::class, 'registrar']);
        Event::listen(VerificacaoExigida::class, [ResponderAAutomacao::class, 'registrar']);
        Event::listen(RequisicaoRecusada::class, [ResponderAAutomacao::class, 'registrar']);

        // Quando cada sessao autenticou (senha, 2FA ou "manter conectado"): o bloqueio de conta
        // derruba a sessao aberta antes dele mesmo que ela so volte depois do fim.
        Event::listen(Login::class, [BloqueioDeConta::class, 'marcarEntrada']);

        // Reativar conta suspensa: Admin (o de sistema) da mesma rede, nunca a propria conta.
        Gate::define('reativar-usuario', fn (Usuario $ator, Usuario $alvo): bool => $ator->ehAdminDoSistema()
            && (int) $ator->rede_id === (int) $alvo->rede_id
            && ! $ator->is($alvo));
    }
}
